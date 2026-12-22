<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ChangeRequestStatus;
use App\Modules\Bookings\Domain\ChangeRequestType;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\BookingChangeRequest;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Bookings\Support\BookingTransitions;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Identity\Models\User;
use App\Shared\Alerts\PartnerAlert;
use App\Shared\Money\Money;
use Illuminate\Support\Carbon;

/**
 * Shared steps of the staff booking actions (console `requestPartnerConfirmation`,
 * `onConfirmed`, `onCompleted`, digest § 4.2), without settlements,
 * commissions or payments (M3 spec § 0). Run in the caller's transaction on
 * a locked booking.
 */
final class BookingLifecycle
{
    /**
     * Console `requestPartnerConfirmation` (bk:178–181): `confirmation_pending`
     * → `partner_confirmation_pending` ("Partner asked to reconfirm"); notify
     * the partner's users "Please confirm booking {ref}"; internal activity.
     */
    public static function requestPartnerConfirmation(Booking $booking, BookingActor $actor): void
    {
        if ($booking->status === BookingStatus::ConfirmationPending) {
            BookingTransitions::set($booking, BookingStatus::PartnerConfirmationPending, 'Partner asked to reconfirm', $actor);
        }
        BookingEffects::notifyPartnerUsers(
            $booking,
            "Please confirm booking {$booking->reference}",
            self::service($booking).' on '.($booking->dateString() ?? 'date to be confirmed'),
            "confirm-request:{$booking->id}",
            $actor->user,
            alert: PartnerAlert::BOOKING_CONFIRM_REQUEST,
            // Every ask emails once; a retry of the same ask on an unchanged booking (same version, same day) does not.
            alertKey: "{$booking->id}:v{$booking->version}:".BusinessDate::today(),
        );
        BookingEffects::activity($booking, "Asked partner to reconfirm {$booking->reference}", null, $actor);
    }

    /**
     * Console `onConfirmed` (bk:201–221) minus the settlement: confirmed
     * at/by; completes `confirm-booking:{id}`; customer-visible activity;
     * notifies the partner and the executive; `reconfirm-event:{id}` when
     * dated; customer outbox `bookingConfirmed`.
     */
    public static function onConfirmed(Booking $booking, BookingActor $actor): void
    {
        $booking->confirmed_at = Carbon::now();
        $booking->confirmed_by_id = $actor->user?->id;
        $booking->save();

        $service = self::service($booking);
        BookingEffects::completeTask("confirm-booking:{$booking->id}", 'Booking confirmed');
        BookingEffects::activity($booking, "Booking {$booking->reference} confirmed", "{$service} · ".Money::formatInr($booking->agreed_amount), $actor, customerVisible: true);

        $title = "Booking confirmed: {$booking->reference}";
        $body = "{$service} on ".($booking->dateString() ?? 'TBC');
        BookingEffects::notifyPartnerUsers($booking, $title, $body, "confirmed:{$booking->id}", $actor->user, alert: PartnerAlert::BOOKING_CONFIRMED);
        BookingEffects::notifyExecutive($booking, $title, $body, "confirmed-exec:{$booking->id}", $actor->user);

        $date = $booking->dateString();
        if ($date !== null) {
            BookingEffects::openTask(
                $booking,
                "reconfirm-event:{$booking->id}",
                "Reconfirm arrangements for {$booking->reference}",
                "{$service} on {$date}",
                BookingEffects::executiveId($booking),
                Priority::Normal,
                self::hoursUntilReconfirm($date),
            );
        }
        BookingEffects::customerOutbox($booking, BookingEffects::CUSTOMER_BOOKING_CONFIRMED, [], BookingEffects::CUSTOMER_BOOKING_CONFIRMED.":{$booking->id}");
    }

    /**
     * Console `onCompleted` (bk:240–254) minus settlement and commission:
     * completed at; completes `confirm-completion:` and `reconfirm-event:`;
     * opens `feedback:{id}` (executive, 48 h); customer outbox
     * `serviceCompleted` then `reviewRequest`.
     */
    public static function onCompleted(Booking $booking): void
    {
        $booking->completed_at = Carbon::now();
        $booking->save();

        BookingEffects::completeTask("confirm-completion:{$booking->id}", 'Service completed');
        BookingEffects::completeTask("reconfirm-event:{$booking->id}", 'Service completed');
        BookingEffects::openTask(
            $booking,
            "feedback:{$booking->id}",
            "Collect customer feedback for {$booking->reference}",
            self::service($booking),
            BookingEffects::executiveId($booking),
            Priority::Normal,
            48,
        );
        BookingEffects::customerOutbox($booking, BookingEffects::CUSTOMER_SERVICE_COMPLETED, [], BookingEffects::CUSTOMER_SERVICE_COMPLETED.":{$booking->id}");
        BookingEffects::customerOutbox($booking, BookingEffects::CUSTOMER_REVIEW_REQUEST, [], BookingEffects::CUSTOMER_REVIEW_REQUEST.":{$booking->id}");
    }

    /**
     * Puts `confirm-booking:{id}` back to "Reconfirm partner and confirm
     * booking {ref}" (24 h) after the partner's confirmation no longer holds
     * (reschedule, replacement, partner unavailable) while staff
     * confirmation is pending. Opens it when none is open.
     */
    public static function resetConfirmTask(Booking $booking): void
    {
        if (! $booking->status->isPending()) {
            return;
        }
        $key = "confirm-booking:{$booking->id}";
        $title = "Reconfirm partner and confirm booking {$booking->reference}";
        if (! BookingEffects::retitleTask($key, $title, 24, Priority::High)) {
            BookingEffects::openTask($booking, $key, $title, self::service($booking), BookingEffects::executiveId($booking), Priority::High, 24);
        }
    }

    /**
     * Closes the booking's open customer change request (if any, and of
     * `$type` when given) with the staff reply. Returns it, or null.
     */
    public static function closeOpenRequest(Booking $booking, bool $approved, string $response, ?User $by, ?ChangeRequestType $type = null): ?BookingChangeRequest
    {
        /** @var BookingChangeRequest|null $request */
        $request = BookingChangeRequest::query()
            ->where('booking_id', $booking->id)
            ->whereIn('status', ChangeRequestStatus::openValues())
            ->when($type !== null, fn ($q) => $q->where('type', $type?->value))
            ->lockForUpdate()
            ->first();
        if ($request === null) {
            return null;
        }
        self::decideRequest($request, $booking, $approved, $response, $by);

        return $request;
    }

    /** Records the decision on a change request (status, reply, who, when), its audit and closes its task. */
    public static function decideRequest(BookingChangeRequest $request, Booking $booking, bool $approved, string $response, ?User $by): void
    {
        $before = $request->status;
        $request->status = $approved ? ChangeRequestStatus::Approved : ChangeRequestStatus::Declined;
        $request->response = $response;
        $request->decided_by_id = $by?->id;
        $request->decided_at = Carbon::now();
        $request->save();

        BookingEffects::completeTask("change-request:{$request->id}", $approved ? 'Approved' : 'Declined');
        BookingEffects::completeTask("change-request:{$booking->id}", $approved ? 'Approved' : 'Declined');
        Audit::record(
            'booking.change_request_decided',
            $request,
            before: ['status' => $before->value],
            after: ['status' => $request->status->value, 'type' => $request->type->value, 'response' => $response],
            actor: $by,
            entityLabel: $booking->reference,
        );
    }

    /**
     * Saves the booking with a new version even when none of its columns
     * changed (a revision, review or change-request decision changed the
     * aggregate). `touch()` is not enough: within the same second it saves nothing.
     */
    public static function bumpVersion(Booking $booking): void
    {
        $booking->version = $booking->version + 1;
        $booking->save();
    }

    public static function service(Booking $booking): string
    {
        return CatalogNames::service($booking->service_category_id);
    }

    /** max(24 h, hours until 09:00 IST three days before the service date) (bk:219–220). */
    public static function hoursUntilReconfirm(string $date): int
    {
        $target = Carbon::parse("{$date} 09:00:00", BusinessDate::TIMEZONE)->subDays(3);
        $hours = (int) ceil(Carbon::now()->diffInMinutes($target, false) / 60);

        return max(24, $hours);
    }
}
