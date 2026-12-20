<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Support;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\RevisionKind;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Support\Carbon;

/**
 * The partner's availability answer (console `applyPartnerAnswer`, M3 spec
 * § 4.1 "Record partner answer"), shared by staff recording it
 * (`/admin/bookings/{id}/partner-answer`) and the partner answering in the
 * workspace. Runs in the caller's transaction on a locked booking whose
 * status the caller already checked.
 *
 * Available: `partner_reconfirmed`, `partner_confirmed_at`;
 * `partner_confirmation_pending` → `confirmation_pending`;
 * `reschedule_requested` → `confirmed` (completes `reconfirm-reschedule:{id}`).
 * Never confirms a pending booking (U3): `confirm-booking:{id}` becomes
 * "Partner confirmed — confirm booking {ref}" (8 h; opened if missing). An
 * open `replace-partner:{id}` completes. Internal activity "{partner}
 * reconfirmed availability for {ref}".
 *
 * Not available: reconfirmation reset; revision `note` "{partner} is NOT
 * available"; task `replace-partner:{id}` (executive, urgent, 4 h);
 * `confirm-booking:{id}` back to "Reconfirm partner and confirm booking
 * {ref}" while pending; activity "{partner} cannot do {ref}"; the executive
 * gets `partner_response` "Partner unavailable: {ref}". Status unchanged.
 *
 * Both: the booking's version moves; audit `booking.partner_answered`.
 */
final class PartnerAnswer
{
    public static function apply(Booking $booking, bool $available, string $note, BookingActor $actor): void
    {
        $partner = (string) ServicePartner::query()->whereKey($booking->partner_id)->value('business_name');
        $available ? self::available($booking, $partner, $note, $actor) : self::unavailable($booking, $partner, $note, $actor);

        Audit::record('booking.partner_answered', $booking, after: ['available' => $available, 'note' => $note], actor: $actor->user, entityLabel: $booking->reference);
    }

    private static function available(Booking $booking, string $partner, string $note, BookingActor $actor): void
    {
        $booking->partner_reconfirmed = true;
        $booking->partner_confirmed_at = Carbon::now();
        if ($booking->status === BookingStatus::PartnerConfirmationPending) {
            BookingTransitions::set($booking, BookingStatus::ConfirmationPending, $note, $actor);
        } elseif ($booking->status === BookingStatus::RescheduleRequested) {
            BookingTransitions::set($booking, BookingStatus::Confirmed, $note, $actor);
            BookingEffects::completeTask("reconfirm-reschedule:{$booking->id}", 'Partner reconfirmed');
        } else {
            self::bump($booking);
        }

        if ($booking->status->isPending()) {
            self::confirmTask($booking, "Partner confirmed — confirm booking {$booking->reference}", 8);
        }
        BookingEffects::completeTask("replace-partner:{$booking->id}", 'Partner reconfirmed');
        BookingEffects::activity($booking, "{$partner} reconfirmed availability for {$booking->reference}", $note, $actor);
    }

    private static function unavailable(Booking $booking, string $partner, string $note, BookingActor $actor): void
    {
        $booking->partner_reconfirmed = false;
        $booking->partner_confirmed_at = null;
        self::bump($booking);

        BookingEffects::revision($booking, RevisionKind::Note, "{$partner} is NOT available", null, null, $actor, $note);
        BookingEffects::openTask(
            $booking,
            "replace-partner:{$booking->id}",
            "Partner unavailable — replace partner for {$booking->reference}",
            $note,
            BookingEffects::executiveId($booking),
            Priority::Urgent,
            4,
        );
        if ($booking->status->isPending()) {
            self::confirmTask($booking, "Reconfirm partner and confirm booking {$booking->reference}", 24);
        }
        BookingEffects::activity($booking, "{$partner} cannot do {$booking->reference}", $note, $actor);
        $n = $booking->revisions()->count();
        BookingEffects::notifyExecutive($booking, "Partner unavailable: {$booking->reference}", $note, "unavailable:{$booking->id}:{$n}", $actor->user, BookingEffects::PARTNER_RESPONSE);
    }

    /** Retitles `confirm-booking:{id}` (due in `$hours`), opening it when none is open. */
    private static function confirmTask(Booking $booking, string $title, int $hours): void
    {
        $key = "confirm-booking:{$booking->id}";
        if (! BookingEffects::retitleTask($key, $title, $hours, Priority::High)) {
            BookingEffects::openTask($booking, $key, $title, CatalogNames::service($booking->service_category_id), BookingEffects::executiveId($booking), Priority::High, $hours);
        }
    }

    /** Saves with a new version even when no column changed (`touch()` saves nothing within the same second). */
    private static function bump(Booking $booking): void
    {
        $booking->version = $booking->version + 1;
        $booking->save();
    }
}
