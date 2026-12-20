<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ChangeRequestType;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/booking-change-requests/{id}/decision {approve, response}`
 * (M3 spec § 4.3, § 5, U5). `bookings.manage`.
 *
 *   - `approve` not a boolean → 422 "Choose whether to approve the request.";
 *   - already decided → 409 "This request was already decided.";
 *   - blank `response` → 422 "Write a reply for the customer." (≤ 1000).
 *
 * A **cancellation** request whose booking is `cancellation_requested` is
 * the booking's cancellation decision (`DecideCancellation`, the response is
 * the decision note): approve cancels the booking, decline restores it.
 *
 * A **modification** request (or a cancellation request whose booking no
 * longer waits for a decision) is only answered: approving does not change
 * the booking — staff then reschedule, change scope or replace the partner.
 * Effects: status, response, decided by/at; `change-request:` task
 * completed; audit `booking.change_request_decided`; customer-visible
 * activity "Change request for {ref} approved|declined"; customer outbox
 * `bookingChanged`. The booking's version moves.
 */
final class DecideChangeRequest
{
    public const APPROVE_REQUIRED = 'Choose whether to approve the request.';

    public const DECIDED = 'This request was already decided.';

    public const RESPONSE_REQUIRED = 'Write a reply for the customer.';

    public function __invoke(Request $request, string $id, User $actor): void
    {
        DB::transaction(function () use ($request, $id, $actor): void {
            [$change, $booking] = ChangeRequestWrite::open($request, $id, $actor);
            $approve = StaffBookingWrite::bool($request->input('approve'), 'approve', self::APPROVE_REQUIRED);
            if (! $change->isOpen()) {
                throw Errors::conflict(self::DECIDED);
            }
            $response = StaffBookingWrite::text($request->input('response'), 'response', self::RESPONSE_REQUIRED);

            if ($change->type === ChangeRequestType::Cancellation && $booking->status === BookingStatus::CancellationRequested) {
                DecideCancellation::decide($booking, $approve, $response, $actor);

                return;
            }

            BookingLifecycle::decideRequest($change, $booking, $approve, $response, $actor);
            BookingLifecycle::bumpVersion($booking);
            $word = $approve ? 'approved' : 'declined';
            $kind = $change->type === ChangeRequestType::Cancellation ? 'Cancellation request' : 'Change request';
            BookingEffects::activity($booking, "{$kind} for {$booking->reference} {$word}", $response, BookingActor::staff($actor), customerVisible: true);
            BookingEffects::customerOutbox($booking, BookingEffects::CUSTOMER_BOOKING_CHANGED, [
                'title' => "Your request for {$booking->reference} was {$word}",
                'body' => $response,
                'change' => "request_{$word}",
                'changeRequestId' => $change->id,
            ]);
        });
    }
}
