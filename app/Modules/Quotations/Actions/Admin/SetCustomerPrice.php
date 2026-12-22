<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\PermissionHolders;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Support\ActivePricing;
use App\Modules\Quotations\Support\CustomerVisibility;
use App\Modules\Quotations\Support\QuotationCommission;
use App\Modules\Quotations\Support\QuotationNotifications;
use App\Modules\Quotations\Support\QuotationRecipients;
use App\Modules\Quotations\Support\ReviewLog;
use App\Modules\Quotations\Support\StaffQuotations;
use App\Shared\Money\CommissionResolver;
use App\Shared\Money\Money;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /admin/quotations/{id}/pricing` `{customerPrice, reason?}` (mock
 * `setCustomerPrice`, spec § 4.4) → `{pendingApproval}`.
 *
 * A price other than payable + standard commission is an override and needs
 * a reason; below the partner payable needs `pricing.override`. An override
 * by someone without `pricing.override` (when overrides need approval) is
 * stored `pending_approval` for a second person (maker-checker, design § 7),
 * with an outbox row and a task for the approvers; otherwise the price is
 * active at once and replaces the previous one.
 */
final class SetCustomerPrice
{
    public const NOT_APPROVED = 'Approve the quotation before setting the customer price.';

    public const INVALID_PRICE = 'Enter a valid customer price.';

    public const REASON_REQUIRED = 'Explain why the price differs from the standard commission.';

    public const BELOW_PAYABLE = 'A customer price below the partner payable amount needs a pricing approver.';

    public const PENDING_EXISTS = 'A price override is already waiting for approval.';

    /** Largest accepted price (paise), well inside 64-bit arithmetic. */
    private const MAX_PRICE = 100_000_000_000_000;

    public function __construct(
        private readonly StaffQuotations $quotations,
        private readonly AutoTasks $tasks,
    ) {}

    /** @return array{pendingApproval: bool} */
    public function __invoke(string $id, mixed $customerPrice, mixed $reason, User $actor): array
    {
        return DB::transaction(function () use ($id, $customerPrice, $reason, $actor): array {
            $q = $this->quotations->find($id, $actor, lock: true);
            $current = $q->status === QuotationStatus::Approved && $q->approved_version !== null ? ActivePricing::for($q) : null;
            if ($current === null) {
                throw Errors::conflict(self::NOT_APPROVED);
            }
            if (! is_int($customerPrice) || $customerPrice <= 0 || $customerPrice > self::MAX_PRICE) {
                throw Errors::make(422, self::INVALID_PRICE, ['customerPrice' => ['Invalid']]);
            }
            $reason = is_string($reason) ? trim($reason) : '';

            $commission = QuotationCommission::resolve($current->partner_payable, $q->partner_id, $q->service_category_id, BusinessDate::today());
            $default = CommissionResolver::defaultCustomerPrice($current->partner_payable, $commission->amount);
            $override = $customerPrice !== $default;
            if ($override && $reason === '') {
                throw Errors::make(422, self::REASON_REQUIRED, ['reason' => ['Required']]);
            }
            $canOverride = $actor->hasAnyPermission('pricing.override');
            if ($customerPrice < $current->partner_payable && ! $canOverride) {
                throw new HttpException(403, self::BELOW_PAYABLE);
            }
            $needsApproval = $override && ! $canOverride && (bool) config('catapp.sourcing.proposal.require_approval_for_overrides', true);
            if ($needsApproval && PricingDecision::query()->where('quotation_id', $q->id)->where('status', PricingStatus::PendingApproval->value)->exists()) {
                throw Errors::conflict(self::PENDING_EXISTS);
            }

            if (! $needsApproval) {
                $current->status = PricingStatus::Replaced;
                $current->save();
            }
            $decision = new PricingDecision;
            $decision->forceFill([
                'quotation_id' => $q->id,
                'quotation_version' => $q->approved_version,
                'partner_payable' => $current->partner_payable,
                'commission' => $customerPrice - $current->partner_payable,
                'customer_price' => $customerPrice,
                'platform_revenue' => $customerPrice - $current->partner_payable,
                'commission_source' => 'manual',
                'override' => $override,
                'override_reason' => $reason !== '' ? $reason : null,
                'status' => $needsApproval ? PricingStatus::PendingApproval : PricingStatus::Active,
                'maker_id' => $actor->id,
                'maker_name' => mb_substr($actor->name, 0, 160),
            ])->save();
            $q->touch();

            $price = Money::formatInr($customerPrice);
            ReviewLog::add($q, $needsApproval ? 'override_requested' : 'price_set', $actor, $price.($reason !== '' ? " — {$reason}" : ''), $q->approved_version);
            Audit::record(
                $needsApproval ? 'pricing.override_requested' : 'pricing.customer_price_set',
                $q,
                before: ['customerPrice' => $current->customer_price],
                after: ['customerPrice' => $customerPrice, 'override' => $override],
                reason: $reason !== '' ? $reason : null,
                actor: $actor,
                entityLabel: $q->reference,
            );

            if ($needsApproval) {
                Outbox::toUsers(
                    QuotationNotifications::QUOTATION_SUBMITTED,
                    PermissionHolders::activeInternalUserIds('pricing.override'),
                    "Price override to approve: {$q->reference}",
                    Money::formatInr($current->customer_price)." → {$price}: {$reason}",
                    "/app/quotations/{$q->id}",
                    "override:{$decision->id}",
                    $actor,
                );
                $this->tasks->open(
                    "override:{$decision->id}",
                    "Approve price override on {$q->reference}",
                    $reason,
                    $q->event_id,
                    ['type' => 'quotation', 'id' => $q->id, 'label' => $q->reference],
                    QuotationRecipients::firstHolderExcept('pricing.override', $actor->id),
                    Priority::High,
                    8,
                );
            }

            if (! $needsApproval) {
                CustomerVisibility::markShownIfVisible($q);
            }

            return ['pendingApproval' => $needsApproval];
        });
    }
}
