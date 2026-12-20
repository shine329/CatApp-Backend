<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Http\Partner;

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Events\Domain\BusinessDate;
use Illuminate\Database\Eloquent\Builder;

/**
 * A partner's booking lists (spec § 4.2, digest Q22), also used by the
 * partner overview. Order: service date (undated last), then reference.
 *
 *   - `upcoming`: active (not cancelled / completed) and undated or dated today or later (IST);
 *   - `past`: everything else;
 *   - `all`.
 */
final class PartnerBookingQuery
{
    public const FILTERS = ['upcoming', 'past', 'all'];

    /** @return Builder<Booking> */
    public static function for(string $partnerId, string $filter = 'all'): Builder
    {
        $today = BusinessDate::today();
        $query = Booking::query()->where('partner_id', $partnerId);
        if ($filter === 'upcoming') {
            $query->whereIn('status', BookingStatus::activeValues())
                ->where(fn ($w) => $w->whereNull('service_date')->orWhereDate('service_date', '>=', $today));
        } elseif ($filter === 'past') {
            $query->where(fn ($w) => $w->whereNotIn('status', BookingStatus::activeValues())
                ->orWhereDate('service_date', '<', $today));
        }

        return $query->orderByRaw('service_date asc nulls last')->orderBy('reference')->orderBy('id');
    }
}
