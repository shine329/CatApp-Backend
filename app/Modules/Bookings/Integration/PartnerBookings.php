<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Integration;

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A partner's bookings for other modules (partner availability, overview,
 * eligibility). "Active" = not cancelled and not completed (digest § 4.2
 * availability rules).
 */
final class PartnerBookings
{
    /** Active bookings of the partner on a date (`Y-m-d`). */
    public static function countOnDate(string $partnerId, string $date): int
    {
        return Booking::query()
            ->where('partner_id', $partnerId)
            ->whereDate('service_date', $date)
            ->whereIn('status', BookingStatus::activeValues())
            ->count();
    }

    /**
     * Active bookings of the partner dated `$from`..`$to` (inclusive, `Y-m-d`),
     * by date then reference.
     *
     * @return Collection<int, Booking>
     */
    public static function inRange(string $partnerId, string $from, string $to): Collection
    {
        return Booking::query()
            ->where('partner_id', $partnerId)
            ->whereNotNull('service_date')
            ->whereDate('service_date', '>=', $from)
            ->whereDate('service_date', '<=', $to)
            ->whereIn('status', BookingStatus::activeValues())
            ->orderBy('service_date')
            ->orderBy('reference')
            ->get();
    }

    /**
     * Bookings holding capacity (console `CAPACITY_STATUSES`) on a date, per
     * partner, for eligibility lists. Partners without bookings are absent.
     *
     * @param  list<string>  $partnerIds
     * @return array<string, int>
     */
    public static function capacityOnDate(array $partnerIds, string $date): array
    {
        if ($partnerIds === []) {
            return [];
        }

        /** @var array<string, int> $out */
        $out = DB::table('bookings')
            ->whereIn('partner_id', $partnerIds)
            ->whereDate('service_date', $date)
            ->whereIn('status', BookingStatus::capacityValues())
            ->groupBy('partner_id')
            ->selectRaw('partner_id, count(*) as n')
            ->pluck('n', 'partner_id')
            ->map(fn ($n): int => (int) $n)
            ->all();

        return $out;
    }
}
