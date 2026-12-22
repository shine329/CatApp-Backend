<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions;

use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Outbox;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerRecipients;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\QuotationActivity;
use App\Modules\Quotations\Support\QuotationNotifications;
use App\Modules\Quotations\Support\ReviewLog;
use App\Modules\Quotations\Support\SystemAudit;

/**
 * On acceptance, supersedes every other open quotation of the service request
 * (mock `supersedeCompeting`, M2 spec § 4.4) and notifies their partners
 * without naming the winning partner. Called by WP-C inside its own
 * transaction (no transaction here; the caller recomputes statuses).
 * Frozen signature (spec § 11.2).
 *
 * Each superseded quotation: status `superseded` (direct), review log by the
 * system, `review-quote:` and `revision:` completed, outbox `quotation_closed`
 * to the partner's users, audit `quotation.superseded` (system), internal
 * activity.
 */
final class SupersedeCompetingQuotations
{
    public const NOTE = 'Closed: the customer booked this service with another option.';

    public const TASK_NOTE = 'Service booked with another option';

    /** Statuses that are closed by another option's acceptance. */
    private const OPEN = ['submitted', 'under_review', 'revision_requested', 'approved'];

    public static function handle(string $serviceRequestId, string $keepQuotationId): void
    {
        $tasks = app(AutoTasks::class);

        $competing = Quotation::query()
            ->where('service_request_id', $serviceRequestId)
            ->where('id', '!=', $keepQuotationId)
            ->whereIn('status', self::OPEN)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($competing as $q) {
            $before = $q->status->value;
            $q->status = QuotationStatus::Superseded;
            $q->save();

            ReviewLog::add($q, 'superseded', null, self::NOTE);
            $tasks->complete("review-quote:{$q->id}", self::TASK_NOTE);
            $tasks->complete("revision:{$q->id}", self::TASK_NOTE);

            $partner = ServicePartner::query()->find($q->partner_id);
            if ($partner !== null) {
                Outbox::toUsers(
                    QuotationNotifications::QUOTATION_CLOSED,
                    PartnerRecipients::partnerUsers($partner),
                    "Quotation closed: {$q->reference}",
                    'The customer went ahead with another option for this service. Thank you for quoting.',
                    "/partner/quotations/{$q->id}",
                    "superseded:{$q->id}",
                    null,
                );
                QuotationNotifications::alertNotSelected($q);
            }
            SystemAudit::record('quotation.superseded', $q, $q->reference, before: ['status' => $before], after: ['status' => 'superseded']);
            QuotationActivity::system($q->event_id, 'quotation', $q->id, "{$q->reference} superseded", self::NOTE);
        }
    }
}
