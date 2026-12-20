<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Support;

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Partners\Domain\AvailabilityKind;
use App\Modules\Partners\Models\PartnerAvailability;
use App\Modules\Partners\Models\ServicePartner;

/**
 * Console `capacityConflict` (elg:71–87, digest § 4.2): whether the
 * booking's partner can take it on its date. Warns; staff may confirm
 * anyway with a reason.
 *
 *   - no date → null;
 *   - a `blocked` mark that day → "The partner has blocked this date.";
 *   - cap = that day's `capacity` mark ?? the partner's `daily_capacity`;
 *     taken = the partner's OTHER bookings that day in capacity-holding
 *     statuses; taken ≥ cap →
 *     "The partner already has {taken} booking(s) on this date (capacity {cap})."
 */
final class CapacityConflict
{
    public const BLOCKED = 'The partner has blocked this date.';

    public static function for(Booking $booking): ?string
    {
        return self::check($booking->partner_id, $booking->dateString(), $booking->id);
    }

    /** The same check for any partner / date (e.g. a replacement partner or a new date). */
    public static function check(string $partnerId, ?string $date, ?string $excludeBookingId = null): ?string
    {
        if ($date === null) {
            return null;
        }
        $marks = PartnerAvailability::query()->where('partner_id', $partnerId)->whereDate('date', $date)->get();
        if ($marks->contains(fn (PartnerAvailability $m): bool => $m->kind === AvailabilityKind::Blocked)) {
            return self::BLOCKED;
        }
        $mark = $marks->first(fn (PartnerAvailability $m): bool => $m->kind === AvailabilityKind::Capacity && $m->capacity !== null);
        $cap = $mark->capacity ?? (int) ServicePartner::query()->whereKey($partnerId)->value('daily_capacity');
        $taken = Booking::query()
            ->where('partner_id', $partnerId)
            ->whereDate('service_date', $date)
            ->whereIn('status', BookingStatus::capacityValues())
            ->when($excludeBookingId !== null, fn ($q) => $q->whereKeyNot($excludeBookingId))
            ->count();

        return $taken >= $cap ? "The partner already has {$taken} booking(s) on this date (capacity {$cap})." : null;
    }
}
