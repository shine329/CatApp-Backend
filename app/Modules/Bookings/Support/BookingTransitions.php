<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Support;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\RevisionKind;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Shared\StateMachine\StateMachine;

/**
 * The only way a booking's status changes (console `setStatus`, spec § 4):
 * asserts the transition (409 `This booking cannot move from "{from}" to
 * "{to}".`), sets `status`, writes a `status` revision `"{from} → {to}"`
 * (underscores as spaces) with `reason`, audits `booking.status_changed`
 * `{before: {status}, after: {status}, reason}`, saves the booking (with any
 * other attribute the caller already set) and recomputes the event's derived
 * statuses. Runs in the caller's transaction; the caller locked the booking.
 */
final class BookingTransitions
{
    public static function set(Booking $booking, BookingStatus $to, ?string $reason, BookingActor $by): void
    {
        $from = $booking->status;
        StateMachine::assert(BookingStatus::ENTITY, $from, $to);
        $reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;

        $booking->status = $to;
        $booking->save();

        BookingEffects::revision($booking, RevisionKind::Status, "{$from->words()} → {$to->words()}", ['status' => $from->value], ['status' => $to->value], $by, $reason);
        Audit::record('booking.status_changed', $booking, before: ['status' => $from->value], after: ['status' => $to->value], reason: $reason, actor: $by->user, entityLabel: $booking->reference);

        self::refreshEvent($booking);
    }

    /** Recomputes the derived statuses of the booking's event (bookings feed the event graph). */
    public static function refreshEvent(Booking $booking): void
    {
        $event = Event::query()->find($booking->event_id);
        if ($event !== null) {
            app(EventStatusRefresher::class)->refresh($event);
        }
    }
}
