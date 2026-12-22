<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ChangeRequestType;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Bookings\Support\BookingTransitions;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Actions\ReleaseAcceptedLines;
use App\Shared\Alerts\PartnerAlert;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/bookings/{id}/cancellation-decision {approve, note}` (console
 * `decideCancellation`, bk:350–394; M3 spec § 4.1: no payments, settlement,
 * commission or refund). `bookings.manage`.
 *
 *   - `approve` not a boolean → 422 "Choose whether to approve the cancellation.";
 *   - status not `cancellation_requested` → 409 "There is no cancellation request.";
 *   - blank note → 422 "Record the decision note.".
 *
 * Completes `cancellation:{id}`. An open customer cancellation request is
 * closed with the note as its `response`.
 *
 * Decline: back to `status_before_cancellation` (else `confirmed`), reason
 * "Cancellation declined: {note}"; cancellation fields cleared; audit
 * `booking.cancellation_declined`; activity "Cancellation request for {ref}
 * declined" (customer-visible and outbox `bookingChanged` when the customer
 * had asked).
 *
 * Approve: → `cancelled`, `cancelled_at`; the accepted line is released
 * (`booking_cancelled`) so the service can be sourced again; any other open
 * booking task is cancelled and an open customer modification request is
 * declined with the note; audit `booking.cancellation_approved`;
 * customer-visible activity "{ref} cancelled"; the partner is told
 * "Booking cancelled: {ref}"; customer outbox `bookingChanged`.
 */
final class DecideCancellation
{
    public const NO_REQUEST = 'There is no cancellation request.';

    public const NOTE_REQUIRED = 'Record the decision note.';

    public const APPROVE_REQUIRED = 'Choose whether to approve the cancellation.';

    public function __invoke(Request $request, string $id, User $actor): void
    {
        DB::transaction(function () use ($request, $id, $actor): void {
            $booking = StaffBookingWrite::open($request, $id, $actor, ['bookings.manage']);
            $approve = StaffBookingWrite::bool($request->input('approve'), 'approve', self::APPROVE_REQUIRED);
            self::decide($booking, $approve, $request->input('note'), $actor);
        });
    }

    /** Shared with the change-request decision (a customer cancellation request). */
    public static function decide(Booking $booking, bool $approve, mixed $note, User $actor): void
    {
        if ($booking->status !== BookingStatus::CancellationRequested) {
            throw Errors::conflict(self::NO_REQUEST);
        }
        $note = StaffBookingWrite::text($note, 'note', self::NOTE_REQUIRED);
        $by = BookingActor::staff($actor);

        BookingEffects::completeTask("cancellation:{$booking->id}", $approve ? 'Cancellation approved' : 'Cancellation declined');
        $customerRequest = BookingLifecycle::closeOpenRequest($booking, $approve, $note, $actor, ChangeRequestType::Cancellation);

        $approve ? self::approve($booking, $note, $by, $actor) : self::decline($booking, $note, $by, $actor, $customerRequest !== null);
    }

    private static function decline(Booking $booking, string $note, BookingActor $by, User $actor, bool $customerAsked): void
    {
        $back = $booking->status_before_cancellation ?? BookingStatus::Confirmed;
        $reason = $booking->cancellation_reason;
        $booking->status_before_cancellation = null;
        $booking->cancellation_reason = null;
        BookingTransitions::set($booking, $back, "Cancellation declined: {$note}", $by);

        Audit::record('booking.cancellation_declined', $booking, before: ['cancellationReason' => $reason], after: ['status' => $back->value], reason: $note, actor: $actor, entityLabel: $booking->reference);
        BookingEffects::activity($booking, "Cancellation request for {$booking->reference} declined", $customerAsked ? $note : null, $by, customerVisible: $customerAsked);
        if ($customerAsked) {
            BookingEffects::customerOutbox($booking, BookingEffects::CUSTOMER_BOOKING_CHANGED, ['change' => 'cancellation_declined', 'response' => $note]);
        }
    }

    private static function approve(Booking $booking, string $note, BookingActor $by, User $actor): void
    {
        $booking->cancelled_at = Carbon::now();
        BookingTransitions::set($booking, BookingStatus::Cancelled, "Cancellation approved: {$note}", $by);

        BookingLifecycle::closeOpenRequest($booking, false, $note, $actor);
        ReleaseAcceptedLines::forBooking($booking->id);
        app(AutoTasks::class)->cancelForRelated('booking', $booking->id);
        BookingTransitions::refreshEvent($booking);

        Audit::record('booking.cancellation_approved', $booking, before: ['cancellationReason' => $booking->cancellation_reason], after: ['status' => BookingStatus::Cancelled->value], reason: $note, actor: $actor, entityLabel: $booking->reference);
        BookingEffects::activity($booking, "{$booking->reference} cancelled", null, $by, customerVisible: true);
        BookingEffects::notifyPartnerUsers(
            $booking,
            "Booking cancelled: {$booking->reference}",
            BookingLifecycle::service($booking).' on '.($booking->dateString() ?? 'TBC').' is cancelled.',
            "cancelled:{$booking->id}",
            $actor,
            alert: PartnerAlert::BOOKING_CHANGED,
            alertNote: 'This booking is cancelled.',
        );
        BookingEffects::customerOutbox($booking, BookingEffects::CUSTOMER_BOOKING_CHANGED, ['change' => 'cancelled']);
    }
}
