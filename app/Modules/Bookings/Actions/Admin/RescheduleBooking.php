<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\RevisionKind;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Bookings\Support\BookingTransitions;
use App\Modules\Bookings\Support\CapacityConflict;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Shared\Alerts\PartnerAlert;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/bookings/{id}/reschedule {date, time?, reason}` (console
 * `rescheduleBooking`, bk:256–278; M3 spec § 4.1). `bookings.manage`.
 *
 *   - blank reason → 422 "A reason is required.";
 *   - `date` not `yyyy-MM-dd` → 422 "Use a date like 2026-12-31."; `time` not `HH:mm` → 422 "Use a time like 18:30.";
 *   - date before today (IST) → 422 "The new date is in the past.";
 *   - completed / cancelled → 409 "Completed or cancelled bookings cannot be rescheduled.".
 *
 * A capacity conflict on the new date only warns (returned as `warning`,
 * not written to the customer-visible activity as the mock did).
 * Sets the date (time kept when absent), clears the partner's
 * reconfirmation; `confirmed` / `preparation` → `reschedule_requested`
 * ("Rescheduled — awaiting partner reconfirmation"); `reschedule_requested`
 * and pending bookings get the `reconfirm-reschedule:{id}` task (high, 24 h).
 * Revision `reschedule`, audit `booking.rescheduled`, customer-visible
 * activity, partner notification, customer outbox `bookingChanged`.
 */
final class RescheduleBooking
{
    public const DATE_PAST = 'The new date is in the past.';

    public const DATE_INVALID = 'Use a date like 2026-12-31.';

    public const TIME_INVALID = 'Use a time like 18:30.';

    public const CLOSED = 'Completed or cancelled bookings cannot be rescheduled.';

    /** @return array{warning: string|null} */
    public function __invoke(Request $request, string $id, User $actor): array
    {
        return DB::transaction(function () use ($request, $id, $actor): array {
            $booking = StaffBookingWrite::open($request, $id, $actor, ['bookings.manage']);
            $reason = StaffBookingWrite::text($request->input('reason'), 'reason', StaffBookingWrite::REASON_REQUIRED);
            $date = $request->input('date');
            if (! BusinessDate::isIsoDate($date)) {
                throw Errors::invalid(['date' => [self::DATE_INVALID]], self::DATE_INVALID);
            }
            /** @var string $date */
            $time = $request->input('time');
            if ($time !== null && $time !== '' && ! BusinessDate::isTime($time)) {
                throw Errors::invalid(['time' => [self::TIME_INVALID]], self::TIME_INVALID);
            }
            /** @var string|null $time */
            $time = $time !== '' ? $time : null;
            if ($date < BusinessDate::today()) {
                throw Errors::invalid(['date' => [self::DATE_PAST]], self::DATE_PAST);
            }
            if (in_array($booking->status, [BookingStatus::Completed, BookingStatus::Cancelled], true)) {
                throw Errors::conflict(self::CLOSED);
            }

            $by = BookingActor::staff($actor);
            $conflict = CapacityConflict::check($booking->partner_id, $date, $booking->id);
            $before = ['serviceDate' => $booking->dateString(), 'startTime' => $booking->start_time];

            $booking->service_date = Carbon::parse($date);
            if ($time !== null) {
                $booking->start_time = $time;
            }
            $booking->partner_reconfirmed = false;
            $booking->partner_confirmed_at = null;
            if (in_array($booking->status, [BookingStatus::Confirmed, BookingStatus::Preparation], true)) {
                BookingTransitions::set($booking, BookingStatus::RescheduleRequested, 'Rescheduled — awaiting partner reconfirmation', $by);
            } else {
                $booking->save();
                BookingTransitions::refreshEvent($booking);
            }
            if ($booking->status === BookingStatus::RescheduleRequested || $booking->status->isPending()) {
                BookingEffects::openTask(
                    $booking,
                    "reconfirm-reschedule:{$booking->id}",
                    "Reconfirm rescheduled booking {$booking->reference}",
                    $reason,
                    BookingEffects::executiveId($booking),
                    Priority::High,
                    24,
                );
            }
            BookingLifecycle::resetConfirmTask($booking);

            $when = $date.($time !== null ? " {$time}" : '');
            $after = ['serviceDate' => $date, 'startTime' => $booking->start_time];
            BookingEffects::revision($booking, RevisionKind::Reschedule, "Rescheduled to {$when}", $before, $after, $by, $reason);
            Audit::record('booking.rescheduled', $booking, before: $before, after: $after, reason: $reason, actor: $actor, entityLabel: $booking->reference);
            // The capacity warning is the partner's business: staff get it in the response, not the customer timeline.
            BookingEffects::activity($booking, "{$booking->reference} rescheduled to {$date}", $reason, $by, customerVisible: true);
            $n = $booking->revisions()->where('kind', RevisionKind::Reschedule->value)->count();
            BookingEffects::notifyPartnerUsers(
                $booking,
                "Booking rescheduled: {$booking->reference}",
                "New date {$date}. Please reconfirm availability.",
                "reschedule:{$booking->id}:{$n}",
                $actor,
                alert: PartnerAlert::BOOKING_CHANGED,
                alertNote: 'The booking was rescheduled. Please confirm your availability for the new date in the partner workspace.',
            );
            BookingEffects::customerOutbox($booking, BookingEffects::CUSTOMER_BOOKING_CHANGED, ['change' => 'rescheduled', 'serviceDate' => $date, 'startTime' => $booking->start_time]);

            return ['warning' => $conflict];
        });
    }
}
