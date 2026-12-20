<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\App;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Actions\RequestCancellation;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ChangeRequestStatus;
use App\Modules\Bookings\Domain\ChangeRequestType;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\BookingChangeRequest;
use App\Modules\Bookings\Support\BookingAccess;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\CustomerAccount;
use App\Shared\Http\Concurrency\VersionCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `POST /app/bookings/{id}/change-requests` `{type, message}` (M3 spec § 5,
 * digest § 10.3). Owner only. Rules and messages of the mobile mock
 * (`requestBookingChange`):
 *
 *   - `type` ∉ modification | cancellation → 422 "Choose modification or cancellation.";
 *   - trimmed message < 5 characters → 422 "Please describe your request.";
 *     > 1000 → 422 "Keep your request under 1000 characters.";
 *   - booking cancelled or completed → 409 "This booking can no longer be changed.";
 *   - an open request (or a cancellation already requested) → 409
 *     "You already have a request in review for this booking.";
 *   - a cancellation the booking machine cannot take (in progress) → 409
 *     "This booking can no longer be cancelled. Contact CatApp support.".
 *
 * Effects: a `submitted` change request. **Cancellation** → the shared
 * `RequestCancellation` (`by = customer`): booking → `cancellation_requested`,
 * task `cancellation:{bookingId}`, customer-visible activity. **Modification**
 * → booking status unchanged (its `version` still moves); task `change-request:{requestId}` "Review
 * change request for {ref}" (executive, else first `bookings.manage`
 * holder; high, 24 h); customer-visible activity "Booking change requested".
 * Both notify the executive (or `bookings.manage` holders) and audit
 * `booking.change_requested`. There is no conversation module yet, so the
 * mock's `bookingModification` message is the staff notification + task.
 */
final class SubmitChangeRequest
{
    public const TYPE_INVALID = 'Choose modification or cancellation.';

    public const MESSAGE_SHORT = 'Please describe your request.';

    public const MESSAGE_LONG = 'Keep your request under 1000 characters.';

    public const CLOSED = 'This booking can no longer be changed.';

    public const OPEN_REQUEST = 'You already have a request in review for this booking.';

    public const NOT_CANCELLABLE = 'This booking can no longer be cancelled. Contact CatApp support.';

    /** Staff notification type for customer requests (console `NotificationType`). */
    public const NOTIFICATION = 'customer_clarification';

    public function __invoke(Request $request, CustomerAccount $account, Customer $customer, string $bookingId): Booking
    {
        $rawType = $request->input('type');
        $type = is_string($rawType) ? ChangeRequestType::tryFrom($rawType) : null;
        if ($type === null) {
            throw Errors::app(['type' => self::TYPE_INVALID]);
        }
        $message = $request->input('message');
        $message = is_string($message) ? trim($message) : '';
        if (mb_strlen($message) < 5) {
            throw Errors::app(['message' => self::MESSAGE_SHORT]);
        }
        if (mb_strlen($message) > 1000) {
            throw Errors::app(['message' => self::MESSAGE_LONG]);
        }

        return DB::transaction(function () use ($request, $account, $customer, $bookingId, $type, $message): Booking {
            $booking = BookingAccess::forCustomer($customer, $bookingId, ownerOnly: true, lock: true);
            VersionCheck::assert($request, $booking);

            if (! $booking->status->isActive()) {
                throw Errors::conflict(self::CLOSED);
            }
            $open = BookingChangeRequest::query()->where('booking_id', $booking->id)
                ->whereIn('status', ChangeRequestStatus::openValues())->exists();
            if ($open || $booking->status === BookingStatus::CancellationRequested) {
                throw Errors::conflict(self::OPEN_REQUEST);
            }
            if ($type === ChangeRequestType::Cancellation && ! in_array(BookingStatus::CancellationRequested, $booking->status->allowedTransitions(), true)) {
                throw Errors::conflict(self::NOT_CANCELLABLE);
            }

            $actor = BookingActor::customer($customer);
            $change = new BookingChangeRequest;
            $change->forceFill([
                'booking_id' => $booking->id,
                'customer_id' => $customer->id,
                'type' => $type,
                'message' => $message,
                'status' => ChangeRequestStatus::Submitted,
            ])->save();

            $label = $type === ChangeRequestType::Cancellation ? 'Cancellation' : 'Change';
            if ($type === ChangeRequestType::Cancellation) {
                RequestCancellation::handle($booking, 'customer', $message, $actor);
            } else {
                // The status stays, but staff writes check the version: an open
                // request must invalidate what staff loaded before it arrived.
                $booking->version = $booking->version + 1;
                $booking->save();
                BookingEffects::openTask(
                    $booking,
                    "change-request:{$change->id}",
                    "Review change request for {$booking->reference}",
                    $message,
                    BookingEffects::executiveOrManager($booking),
                    Priority::High,
                    24,
                );
                BookingEffects::activity($booking, 'Booking change requested', "{$booking->reference}: {$message}", $actor, customerVisible: true);
            }

            Audit::record(
                'booking.change_requested',
                $booking,
                after: ['changeRequestId' => $change->id, 'type' => $type->value, 'message' => $message],
                actor: $account,
                entityLabel: $booking->reference,
            );
            BookingEffects::notifyExecutive(
                $booking,
                "{$label} request for {$booking->reference}",
                $message,
                "change-request:{$change->id}",
                null,
                self::NOTIFICATION,
                managersIfNone: true,
                payload: ['changeRequestId' => $change->id],
            );

            return $booking->refresh();
        });
    }
}
