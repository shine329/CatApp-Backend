<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Support\CustomerVisibility;
use App\Modules\Quotations\Support\ReviewLog;
use App\Modules\Quotations\Support\StaffQuotations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /admin/quotations/{id}/pricing/{pricingId}/decision` `{approve,
 * note?}` (mock `decideOverride`, spec § 4.4). The maker can never decide
 * their own override, super admins included (403; the DB check
 * `checker_id <> maker_id` backs it). Approve: the override becomes active
 * and replaces the current price; reject: `rejected`. Completes
 * `override:{pricingId}`; review log; audit.
 */
final class DecideOverride
{
    public const NO_PENDING = 'There is no pending override with this id.';

    public const OWN_OVERRIDE = 'You cannot approve your own override.';

    public function __construct(
        private readonly StaffQuotations $quotations,
        private readonly AutoTasks $tasks,
    ) {}

    public function __invoke(string $id, string $pricingId, mixed $approve, mixed $note, User $actor): void
    {
        DB::transaction(function () use ($id, $pricingId, $approve, $note, $actor): void {
            $q = $this->quotations->find($id, $actor, lock: true);
            if (! is_bool($approve)) {
                throw Errors::invalid(['approve' => ['Must be true or false.']]);
            }
            $note = is_string($note) && trim($note) !== '' ? trim($note) : null;

            $pr = PricingDecision::query()->where('quotation_id', $q->id)->whereKey($pricingId)->lockForUpdate()->first();
            if ($pr === null || $pr->status !== PricingStatus::PendingApproval) {
                throw Errors::conflict(self::NO_PENDING);
            }
            if ($pr->maker_id === $actor->id) {
                throw new HttpException(403, self::OWN_OVERRIDE);
            }

            if ($approve) {
                PricingDecision::query()
                    ->where('quotation_id', $q->id)
                    ->where('status', PricingStatus::Active->value)
                    ->update(['status' => PricingStatus::Replaced->value, 'updated_at' => Carbon::now()]);
            }
            $pr->status = $approve ? PricingStatus::Active : PricingStatus::Rejected;
            $pr->checker_id = $actor->id;
            $pr->decided_at = Carbon::now();
            $pr->decided_note = $note;
            $pr->save();
            $q->touch();

            ReviewLog::add($q, $approve ? 'override_approved' : 'override_rejected', $actor, $note, $pr->quotation_version);
            $this->tasks->complete("override:{$pr->id}");
            Audit::record(
                $approve ? 'pricing.override_approved' : 'pricing.override_rejected',
                $q,
                after: ['customerPrice' => $pr->customer_price],
                reason: $note,
                actor: $actor,
                entityLabel: $q->reference,
            );
            // Approved or rejected, nothing is pending any more: the quotation may now be customer-visible.
            CustomerVisibility::markShownIfVisible($q);
        });
    }
}
