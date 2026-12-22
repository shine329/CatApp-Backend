<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\RevisionKind;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Bookings\Support\BookingTransitions;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\PartnerService;
use App\Modules\Partners\Models\ServicePartner;
use App\Shared\Alerts\PartnerAlert;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/bookings/{id}/replace-partner {partnerId, partnerPayable, reason}`
 * (console `replacePartner`, bk:280–310; M3 spec § 4.1, no settlement).
 * `bookings.manage`.
 *
 *   - partner unknown, not verified or not active → 422 "The replacement partner must be verified and active.";
 *   - partner does not offer the service → 422 "The replacement partner does not offer this service.";
 *   - the current partner → 422 "Choose a different partner.";
 *   - blank reason → 422 "A reason is required.";
 *   - `partnerPayable` not an integer → 422 "Amount must be in whole paise.";
 *     ≤ 0 → 422 "The partner payable must be above zero.";
 *     above the agreed amount → 422 "The partner payable cannot be more than the agreed amount.";
 *   - cancelled / completed → 409 "This booking is closed.".
 *
 * Sets the partner and payable (margin recomputed), clears the
 * reconfirmation; revision `partner_replaced`; audit
 * `booking.partner_replaced`; completes `replace-partner:{id}`; tells the
 * old partner "Booking reassigned: {ref}"; `confirmed` / `preparation` →
 * `reschedule_requested` ("Awaiting new partner confirmation"); asks the new
 * partner to confirm; customer outbox `bookingChanged` (no partner details).
 */
final class ReplacePartner
{
    public const NOT_BOOKABLE = 'The replacement partner must be verified and active.';

    public const NO_SERVICE = 'The replacement partner does not offer this service.';

    public const SAME_PARTNER = 'Choose a different partner.';

    public const PAYABLE_ZERO = 'The partner payable must be above zero.';

    public const PAYABLE_ABOVE_AGREED = 'The partner payable cannot be more than the agreed amount.';

    public function __invoke(Request $request, string $id, User $actor): void
    {
        DB::transaction(function () use ($request, $id, $actor): void {
            $booking = StaffBookingWrite::open($request, $id, $actor, ['bookings.manage']);

            $partnerId = $request->input('partnerId');
            $partner = is_string($partnerId) && strlen($partnerId) === 26 ? ServicePartner::query()->find(strtolower($partnerId)) : null;
            if ($partner === null || ! $partner->isBookable()) {
                throw Errors::invalid(['partnerId' => [self::NOT_BOOKABLE]], self::NOT_BOOKABLE);
            }
            if (! PartnerService::query()->where('partner_id', $partner->id)->where('service_category_id', $booking->service_category_id)->exists()) {
                throw Errors::invalid(['partnerId' => [self::NO_SERVICE]], self::NO_SERVICE);
            }
            if ($partner->id === $booking->partner_id) {
                throw Errors::invalid(['partnerId' => [self::SAME_PARTNER]], self::SAME_PARTNER);
            }
            $reason = StaffBookingWrite::text($request->input('reason'), 'reason', StaffBookingWrite::REASON_REQUIRED);
            $payable = StaffBookingWrite::paise($request->input('partnerPayable'), 'partnerPayable');
            if ($payable <= 0) {
                throw Errors::invalid(['partnerPayable' => [self::PAYABLE_ZERO]], self::PAYABLE_ZERO);
            }
            if ($payable > $booking->agreed_amount) {
                throw Errors::invalid(['partnerPayable' => [self::PAYABLE_ABOVE_AGREED]], self::PAYABLE_ABOVE_AGREED);
            }
            if (! $booking->status->isActive()) {
                throw Errors::conflict(StaffBookingWrite::CLOSED);
            }

            $by = BookingActor::staff($actor);
            $oldPartnerId = $booking->partner_id;
            $oldName = (string) ServicePartner::query()->whereKey($oldPartnerId)->value('business_name');
            $before = ['partnerId' => $oldPartnerId, 'partnerName' => $oldName, 'partnerPayable' => $booking->partner_payable];
            $after = ['partnerId' => $partner->id, 'partnerName' => $partner->business_name, 'partnerPayable' => $payable];

            $booking->partner_id = $partner->id;
            $booking->setAmounts($booking->agreed_amount, $payable);
            $booking->partner_reconfirmed = false;
            $booking->partner_confirmed_at = null;
            $booking->save();

            BookingEffects::revision($booking, RevisionKind::PartnerReplaced, "Partner replaced: {$oldName} → {$partner->business_name}", $before, $after, $by, $reason);
            Audit::record('booking.partner_replaced', $booking, before: $before, after: $after, reason: $reason, actor: $actor, entityLabel: $booking->reference);
            BookingEffects::completeTask("replace-partner:{$booking->id}", 'Partner replaced');
            BookingEffects::notifyPartnerUsers(
                $booking,
                "Booking reassigned: {$booking->reference}",
                'CatApp has reassigned this booking.',
                "reassigned:{$booking->id}:{$oldPartnerId}",
                $actor,
                link: '/partner/bookings',
                partnerId: $oldPartnerId,
                alert: PartnerAlert::BOOKING_CHANGED,
                alertNote: 'CatApp has reassigned this booking to another partner. You no longer need to keep this date for it.',
            );
            if (in_array($booking->status, [BookingStatus::Confirmed, BookingStatus::Preparation], true)) {
                BookingTransitions::set($booking, BookingStatus::RescheduleRequested, 'Awaiting new partner confirmation', $by);
            } else {
                BookingTransitions::refreshEvent($booking);
            }
            BookingLifecycle::resetConfirmTask($booking);
            BookingEffects::activity($booking, "{$booking->reference}: partner replaced by {$partner->business_name}", $reason, $by);
            BookingLifecycle::requestPartnerConfirmation($booking, $by);
            BookingEffects::customerOutbox($booking, BookingEffects::CUSTOMER_BOOKING_CHANGED, ['change' => 'partner_replaced']);
        });
    }
}
