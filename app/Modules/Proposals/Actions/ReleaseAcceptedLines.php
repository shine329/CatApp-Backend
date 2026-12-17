<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Actions;

use App\Modules\Events\Support\AutoTasks;
use App\Modules\Proposals\Models\AcceptedLine;
use Illuminate\Support\Carbon;

/**
 * Releases unreleased accepted lines when the acceptance no longer holds
 * (decision 13: event or service request cancelled). Called by WP-A inside
 * its cancel transactions. Frozen signatures (spec § 11.2).
 *
 * Sets `released_at` / `released_reason` (the only mutable columns besides
 * `booking_id`) and cancels each line's open `confirm-booking` task. The
 * caller recomputes the event status.
 */
final class ReleaseAcceptedLines
{
    public static function forEvent(string $eventId, string $reason): void
    {
        self::release(AcceptedLine::query()->where('event_id', $eventId)->whereNull('released_at')->lockForUpdate()->get(), $reason);
    }

    public static function forServiceRequest(string $srId, string $reason): void
    {
        self::release(AcceptedLine::query()->where('service_request_id', $srId)->whereNull('released_at')->lockForUpdate()->get(), $reason);
    }

    /** @param iterable<AcceptedLine> $lines */
    private static function release(iterable $lines, string $reason): void
    {
        $tasks = app(AutoTasks::class);
        $now = Carbon::now();
        foreach ($lines as $line) {
            $line->released_at = $now;
            $line->released_reason = mb_substr($reason, 0, 1000);
            $line->save();
            $tasks->cancelForRelated('accepted_line', $line->id);
        }
    }
}
