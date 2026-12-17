<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\OpenBookings;
use App\Modules\Quotations\Support\ReviewLog;
use App\Modules\Quotations\Support\SystemAudit;
use Illuminate\Support\Facades\DB;

/**
 * Daily quotation expiry (mock `expireQuotations`, spec § 7.5): quotations
 * in `submitted, under_review, revision_requested, approved` whose latest
 * version is valid until before today (IST) become `expired` — unless a live
 * acceptance uses them. Review log `expired` "Validity ended {date}" by the
 * system, completes `review-quote:` / `revision:`, audit `quotation.expired`
 * (system), recompute. One transaction per quotation.
 */
final class ExpireQuotations
{
    public function __construct(
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    /** @return int number of quotations expired */
    public function __invoke(?string $today = null): int
    {
        $today ??= BusinessDate::today();
        $validUntil = DB::getDriverName() === 'pgsql' ? "v.content->>'validUntil'" : "json_extract(v.content, '$.validUntil')";

        $ids = DB::table('quotations')
            ->join('quotation_versions as v', function ($join): void {
                $join->on('v.quotation_id', '=', 'quotations.id')->on('v.version', '=', 'quotations.current_version');
            })
            ->whereIn('quotations.status', QuotationStatus::expirableValues())
            ->whereRaw("{$validUntil} < ?", [$today])
            ->orderBy('quotations.id')
            ->pluck('quotations.id')
            ->all();

        $count = 0;
        foreach ($ids as $id) {
            $count += DB::transaction(function () use ($id, $today): int {
                $q = Quotation::query()->whereKey($id)->lockForUpdate()->first();
                if ($q === null || ! in_array($q->status->value, QuotationStatus::expirableValues(), true)) {
                    return 0;
                }
                $validUntil = $q->latestVersion()?->validUntil();
                if ($validUntil === null || $validUntil >= $today || OpenBookings::exist($q->id)) {
                    return 0;
                }

                $before = $q->status->value;
                $q->status = QuotationStatus::Expired;
                $q->save();
                ReviewLog::add($q, 'expired', null, "Validity ended {$validUntil}");
                $this->tasks->complete("review-quote:{$q->id}", 'Quotation expired');
                $this->tasks->complete("revision:{$q->id}", 'Quotation expired');
                SystemAudit::record('quotation.expired', $q, $q->reference, before: ['status' => $before], after: ['status' => 'expired'], reason: "Validity ended {$validUntil}");

                $event = Event::query()->find($q->event_id);
                if ($event !== null) {
                    $this->status->refresh($event, $today);
                }

                return 1;
            });
        }

        return $count;
    }
}
