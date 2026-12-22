<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerRecipients;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Domain\QuotationVersionKind;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Support\CustomerVisibility;
use App\Modules\Quotations\Support\QuotationActivity;
use App\Modules\Quotations\Support\QuotationCommission;
use App\Modules\Quotations\Support\QuotationNotifications;
use App\Modules\Quotations\Support\ReviewLog;
use App\Modules\Quotations\Support\StaffQuotations;
use App\Shared\Money\CommissionResolver;
use App\Shared\Money\Money;
use App\Shared\StateMachine\StateMachine;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /admin/quotations/{id}/approve` `{version, note?}` (mock
 * `approveQuotation`, spec § 4.4). Gates, in order: version exists (404),
 * is the latest (409), a negotiated version has the partner's agreement
 * (409), is still valid (409), the machine (skipped when already approved),
 * the service is not cancelled (409).
 *
 * Approval writes the default pricing decision: partner payable = version
 * total, commission resolved on it (rules, partner agreement, category,
 * default), customer price = payable + commission. The previous active
 * pricing is replaced. Completes `review-quote:`, opens
 * `create-proposal:{eventId}` when the event has no open proposal; activity,
 * audit, outbox to the partner and the executive; recompute.
 */
final class ApproveQuotation
{
    public const NOT_LATEST = 'Only the latest version can be approved.';

    public const NO_AGREEMENT = 'Record the partner’s agreement to the negotiated version before approving it.';

    public const EXPIRED = 'This quotation has expired.';

    public const SERVICE_CANCELLED = 'The service was cancelled.';

    public function __construct(
        private readonly StaffQuotations $quotations,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, mixed $version, mixed $note, User $actor): void
    {
        $note = is_string($note) && trim($note) !== '' ? trim($note) : null;

        DB::transaction(function () use ($id, $version, $note, $actor): void {
            $q = $this->quotations->find($id, $actor, lock: true);
            if (! is_int($version)) {
                throw Errors::invalid(['version' => ['Choose the version to approve.']]);
            }
            $v = $q->versionRow($version);
            if ($v === null) {
                throw new HttpException(404, "Version {$version} not found.");
            }
            if ($version !== $q->current_version) {
                throw Errors::conflict(self::NOT_LATEST);
            }
            if ($v->kind === QuotationVersionKind::Negotiated && $v->partner_agreed !== true) {
                throw Errors::conflict(self::NO_AGREEMENT);
            }
            $today = BusinessDate::today();
            $validUntil = $v->validUntil();
            if ($validUntil === null || $validUntil < $today) {
                throw Errors::conflict(self::EXPIRED);
            }
            if ($q->status !== QuotationStatus::Approved) {
                StateMachine::assert(QuotationStatus::ENTITY, $q->status, QuotationStatus::Approved);
            }
            if (ServiceRequest::query()->whereKey($q->service_request_id)->whereNotNull('cancelled_at')->exists()) {
                throw Errors::conflict(self::SERVICE_CANCELLED);
            }

            $q->status = QuotationStatus::Approved;
            $q->approved_version = $version;
            $q->save();
            ReviewLog::add($q, 'approved', $actor, $note, $version);

            $commission = QuotationCommission::resolve($v->total, $q->partner_id, $q->service_category_id, $today);
            $price = CommissionResolver::defaultCustomerPrice($v->total, $commission->amount);
            PricingDecision::query()
                ->where('quotation_id', $q->id)
                ->where('status', PricingStatus::Active->value)
                ->update(['status' => PricingStatus::Replaced->value, 'updated_at' => now()]);
            $pricing = new PricingDecision;
            $pricing->forceFill([
                'quotation_id' => $q->id,
                'quotation_version' => $version,
                'partner_payable' => $v->total,
                'commission' => $commission->amount,
                'customer_price' => $price,
                'platform_revenue' => $commission->amount,
                'commission_source' => $commission->source,
                'commission_rule_id' => $commission->ruleId,
                'override' => false,
                'status' => PricingStatus::Active,
                'maker_id' => $actor->id,
                'maker_name' => mb_substr($actor->name, 0, 160),
            ])->save();

            $event = $q->event;
            /** @var ServicePartner $partner */
            $partner = ServicePartner::query()->findOrFail($q->partner_id);
            $this->tasks->complete("review-quote:{$q->id}", 'Approved');
            $openProposal = Proposal::query()
                ->where('event_id', $event->id)
                ->whereIn('status', ['draft', 'pending_approval', 'approved'])
                ->exists();
            if (! $openProposal) {
                $this->tasks->open(
                    "create-proposal:{$event->id}",
                    'Create a proposal for '.($event->reference ?? $event->name),
                    null,
                    $event->id,
                    null,
                    $event->assigned_executive_id,
                );
            }

            QuotationActivity::staff(
                $event->id,
                'quotation',
                $q->id,
                "{$q->reference} v{$version} approved for proposals",
                "{$partner->business_name} · partner ".Money::formatInr($v->total).' · customer price '.Money::formatInr($price),
                $actor,
            );
            Audit::record(
                'quotation.approved',
                $q,
                after: ['version' => $version, 'partnerPayable' => $v->total, 'customerPrice' => $price, 'commission' => $commission->amount],
                reason: $note,
                actor: $actor,
                entityLabel: $q->reference,
            );
            Outbox::toUsers(
                QuotationNotifications::QUOTATION_APPROVED,
                PartnerRecipients::partnerUsers($partner),
                "Quotation shortlisted: {$q->reference}",
                'CatApp will include your quotation in a proposal to the customer.',
                "/partner/quotations/{$q->id}",
                "approved:{$q->id}:v{$version}",
                $actor,
            );
            if ($event->assigned_executive_id !== null) {
                Outbox::toUsers(
                    QuotationNotifications::QUOTATION_APPROVED,
                    [$event->assigned_executive_id],
                    "Quotation approved: {$q->reference}",
                    CatalogNames::service($q->service_category_id).' is ready for a proposal.',
                    "/app/events/{$event->id}",
                    "approved-exec:{$q->id}:v{$version}",
                    $actor,
                );
            }

            // M3b: visible to the customer at once (when every rule holds); the partner is emailed the first time.
            CustomerVisibility::markShownIfVisible($q);

            $this->status->refresh($event);
        });
    }
}
