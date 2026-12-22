<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Domain\RevisionKind;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Shared\Alerts\PartnerAlert;
use App\Shared\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/bookings/{id}/scope {scope[], amountDelta, partnerPayableDelta?, reason}`
 * (console `modifyScope`, bk:312–335; M3 spec § 4.1: the partner payable
 * may change too and the margin is recomputed; no payments).
 * `bookings.manage`.
 *
 *   - blank reason → 422 "A reason is required.";
 *   - `scope` not a list of 1–50 non-blank texts (≤ 200 each) → 422 "List what the booking includes.";
 *   - a delta that is not an integer → 422 "Amount must be in whole paise.";
 *   - agreed + delta ≤ 0 → 422 "The agreed amount must stay above zero.";
 *   - payable + delta ≤ 0 → 422 "The partner payable must stay above zero.";
 *   - margin < 0 → 422 "The partner payable cannot be more than the agreed amount.";
 *   - cancelled / completed → 409 "This booking is closed.".
 *
 * Revision `scope_change` "Scope changed (+₹x)", audit
 * `booking.scope_changed`, customer-visible activity "{ref}: scope
 * changed", partner notification "Booking scope changed: {ref}" (not in
 * the mock: the partner delivers the scope), customer outbox `bookingChanged`.
 */
final class ChangeScope
{
    public const SCOPE_INVALID = 'List what the booking includes.';

    public const AGREED_ZERO = 'The agreed amount must stay above zero.';

    public const PAYABLE_ZERO = 'The partner payable must stay above zero.';

    public function __invoke(Request $request, string $id, User $actor): void
    {
        DB::transaction(function () use ($request, $id, $actor): void {
            $booking = StaffBookingWrite::open($request, $id, $actor, ['bookings.manage']);
            $reason = StaffBookingWrite::text($request->input('reason'), 'reason', StaffBookingWrite::REASON_REQUIRED);
            $scope = self::scope($request->input('scope'));
            $delta = StaffBookingWrite::paise($request->input('amountDelta'), 'amountDelta');
            $payableDelta = $request->input('partnerPayableDelta') === null ? 0 : StaffBookingWrite::paise($request->input('partnerPayableDelta'), 'partnerPayableDelta');
            $agreed = $booking->agreed_amount + $delta;
            $payable = $booking->partner_payable + $payableDelta;
            if ($agreed <= 0) {
                throw Errors::invalid(['amountDelta' => [self::AGREED_ZERO]], self::AGREED_ZERO);
            }
            if ($payable <= 0) {
                throw Errors::invalid(['partnerPayableDelta' => [self::PAYABLE_ZERO]], self::PAYABLE_ZERO);
            }
            if ($payable > $agreed) {
                throw Errors::invalid(['partnerPayableDelta' => [ReplacePartner::PAYABLE_ABOVE_AGREED]], ReplacePartner::PAYABLE_ABOVE_AGREED);
            }
            if (! $booking->status->isActive()) {
                throw Errors::conflict(StaffBookingWrite::CLOSED);
            }

            $by = BookingActor::staff($actor);
            $before = ['scope' => $booking->scope, 'agreedAmount' => $booking->agreed_amount, 'partnerPayable' => $booking->partner_payable];
            $booking->scope = $scope;
            $booking->setAmounts($agreed, $payable);
            $booking->save();
            $after = ['scope' => $scope, 'agreedAmount' => $agreed, 'partnerPayable' => $payable];

            $summary = $delta !== 0 ? 'Scope changed ('.($delta > 0 ? '+' : '').Money::formatInr($delta).')' : 'Scope changed';
            BookingEffects::revision($booking, RevisionKind::ScopeChange, $summary, $before, $after, $by, $reason);
            Audit::record('booking.scope_changed', $booking, before: $before, after: $after, reason: $reason, actor: $actor, entityLabel: $booking->reference);
            BookingEffects::activity($booking, "{$booking->reference}: scope changed", null, $by, customerVisible: true);
            $n = $booking->revisions()->where('kind', RevisionKind::ScopeChange->value)->count();
            BookingEffects::notifyPartnerUsers($booking, "Booking scope changed: {$booking->reference}", 'CatApp changed what this booking includes. Check the booking for details.', "scope:{$booking->id}:{$n}", $actor, alert: PartnerAlert::BOOKING_CHANGED, alertNote: 'CatApp changed what this booking includes. Please check the booking for details.');
            BookingEffects::customerOutbox($booking, BookingEffects::CUSTOMER_BOOKING_CHANGED, ['change' => 'scope_changed', 'agreedAmount' => $agreed]);
        });
    }

    /** @return list<string> */
    private static function scope(mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw) || $raw === [] || count($raw) > 50) {
            throw Errors::invalid(['scope' => [self::SCOPE_INVALID]], self::SCOPE_INVALID);
        }
        $out = [];
        foreach ($raw as $item) {
            $text = is_string($item) ? trim($item) : '';
            if ($text === '' || mb_strlen($text) > 200) {
                throw Errors::invalid(['scope' => [self::SCOPE_INVALID]], self::SCOPE_INVALID);
            }
            $out[] = $text;
        }

        return $out;
    }
}
