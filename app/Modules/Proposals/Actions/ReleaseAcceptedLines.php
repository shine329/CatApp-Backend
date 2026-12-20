<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Actions;

use App\Modules\Events\Support\AutoTasks;
use App\Modules\Proposals\Models\AcceptedLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Releases unreleased accepted lines when the acceptance no longer holds, so
 * the service can be sourced and accepted again (M2 decision 13, M3 spec
 * § 3 and § 4.1):
 *
 *   - `forEvent` / `forServiceRequest`: the event or service request was
 *     cancelled. Lines whose booking is still live (not cancelled) are kept:
 *     the cancel actions refuse open bookings first, and a completed booking
 *     keeps its line;
 *   - `forBooking`: the booking was cancelled (reason `booking_cancelled`).
 *
 * Sets `released_at` / `released_reason` (the only mutable columns besides
 * `booking_id`) and cancels open tasks related to the line. The caller
 * recomputes the event status. Frozen signatures (M2 spec § 11.2).
 */
final class ReleaseAcceptedLines
{
    /** `released_reason` of a line whose booking was cancelled. */
    public const BOOKING_CANCELLED = 'booking_cancelled';

    public static function forEvent(string $eventId, string $reason): void
    {
        self::release(self::withoutLiveBooking(AcceptedLine::query()->where('event_id', $eventId)), $reason);
    }

    public static function forServiceRequest(string $srId, string $reason): void
    {
        self::release(self::withoutLiveBooking(AcceptedLine::query()->where('service_request_id', $srId)), $reason);
    }

    /** The accepted line of a cancelled booking (no-op when already released). */
    public static function forBooking(string $bookingId, string $reason = self::BOOKING_CANCELLED): void
    {
        self::release(AcceptedLine::query()->where('booking_id', $bookingId)->whereNull('released_at')->lockForUpdate()->get(), $reason);
    }

    /**
     * Unreleased lines with no booking, or whose booking is cancelled.
     *
     * @param  Builder<AcceptedLine>  $query
     * @return iterable<AcceptedLine>
     */
    private static function withoutLiveBooking(Builder $query): iterable
    {
        return $query
            ->whereNull('released_at')
            ->where(fn (Builder $w) => $w->whereNull('booking_id')->orWhereExists(fn ($b) => $b->selectRaw('1')
                ->from('bookings')
                ->whereColumn('bookings.id', 'accepted_lines.booking_id')
                ->where('bookings.status', 'cancelled')))
            ->lockForUpdate()
            ->get();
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
