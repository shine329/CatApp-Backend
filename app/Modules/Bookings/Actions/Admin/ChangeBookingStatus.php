<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Support\BookingAccess;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Bookings\Support\BookingTransitions;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Concurrency\VersionCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/bookings/{id}/status {to, reason?}` (console
 * `transitionBooking`, bk:223–237; M3 spec § 4.1). `bookings.manage` or
 * `bookings.confirm`; the executive may only set `completed`.
 *
 *   - unknown `to` → 422 "Choose a status.";
 *   - `confirmed` from a pending status → the confirm action (`reason` is the
 *     override reason; needs `bookings.confirm`);
 *   - `confirmed` from `reschedule_requested` without reconfirmation → 409
 *     "The partner has not reconfirmed the new arrangements yet. Ask the
 *     partner to confirm, or record their answer first.";
 *   - any move out of `cancellation_requested` → 409 "Decline the cancellation request instead.";
 *   - `cancelled` or `cancellation_requested` → 409 "Use the cancellation request instead.";
 *   - `disputed` with a blank reason → 422 "Describe the dispute." (kept in `dispute_reason`);
 *   - everything else per the machine (409).
 *
 * Activity "{ref}: {status}" (customer-visible for `completed` only);
 * `completed` runs `onCompleted` (feedback task, `serviceCompleted` and
 * `reviewRequest` outbox).
 */
final class ChangeBookingStatus
{
    public const STATUS_REQUIRED = 'Choose a status.';

    public const NOT_RECONFIRMED = 'The partner has not reconfirmed the new arrangements yet. Ask the partner to confirm, or record their answer first.';

    public const DECLINE_INSTEAD = 'Decline the cancellation request instead.';

    public const USE_CANCELLATION = 'Use the cancellation request instead.';

    public const DISPUTE_REQUIRED = 'Describe the dispute.';

    public function __invoke(Request $request, string $id, User $actor): void
    {
        DB::transaction(function () use ($request, $id, $actor): void {
            $booking = BookingAccess::forStaff($actor, $id, lock: true);
            $manager = $actor->hasAnyPermission('bookings.manage', 'bookings.confirm');
            if (! $manager && ! StaffBookingWrite::isExecutive($booking, $actor)) {
                throw StaffBookingWrite::forbidden();
            }
            VersionCheck::assert($request, $booking, required: true);

            $raw = $request->input('to');
            $to = is_string($raw) ? BookingStatus::tryFrom($raw) : null;
            if ($to === null) {
                throw Errors::invalid(['to' => [self::STATUS_REQUIRED]], self::STATUS_REQUIRED);
            }
            if (! $manager && $to !== BookingStatus::Completed) {
                throw StaffBookingWrite::forbidden();
            }
            $reason = StaffBookingWrite::optionalText($request->input('reason'), 'reason');
            $by = BookingActor::staff($actor);
            $from = $booking->status;

            if ($to === BookingStatus::Confirmed && $from->isPending()) {
                if (! $actor->hasAnyPermission('bookings.confirm')) {
                    throw StaffBookingWrite::forbidden();
                }
                ConfirmBooking::confirm($booking, $reason, $by);

                return;
            }
            if ($from === BookingStatus::CancellationRequested && $to !== BookingStatus::Cancelled) {
                throw Errors::conflict(self::DECLINE_INSTEAD);
            }
            if ($to === BookingStatus::Cancelled || $to === BookingStatus::CancellationRequested) {
                throw Errors::conflict(self::USE_CANCELLATION);
            }
            if ($to === BookingStatus::Confirmed && $from === BookingStatus::RescheduleRequested && ! $booking->partner_reconfirmed) {
                throw Errors::conflict(self::NOT_RECONFIRMED);
            }
            if ($to === BookingStatus::Disputed) {
                if ($reason === null) {
                    throw Errors::invalid(['reason' => [self::DISPUTE_REQUIRED]], self::DISPUTE_REQUIRED);
                }
                $booking->dispute_reason = $reason;
            }

            BookingTransitions::set($booking, $to, $reason, $by);
            if ($to === BookingStatus::Confirmed && $from === BookingStatus::RescheduleRequested) {
                BookingEffects::completeTask("reconfirm-reschedule:{$booking->id}", 'Booking confirmed');
            }
            if ($to === BookingStatus::Completed) {
                BookingLifecycle::onCompleted($booking);
            }
            $completed = $to === BookingStatus::Completed;
            BookingEffects::activity($booking, "{$booking->reference}: {$to->words()}", $completed ? null : $reason, $by, customerVisible: $completed);
        });
    }
}
