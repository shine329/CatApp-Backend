<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Http\Partner;

use App\Modules\Bookings\Http\Partner\PartnerBookingPresenter;
use App\Modules\Bookings\Integration\PartnerBookings;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Sourcing\Actions\SetOwnAvailability;
use App\Modules\Sourcing\Support\AvailabilityRange;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in partner's own calendar (mock `ownAvailability` / `setOwnAvailability`, M2 spec § 4.3). */
final class AvailabilityController
{
    /**
     * `GET /partner/availability?from&to` → `{marks, bookings, dailyCapacity}`;
     * `bookings` = the partner's active bookings dated in the range, as
     * partner `BookingRow`s (M3 spec § 4.2).
     */
    public function show(Request $request): JsonResponse
    {
        $partner = self::partner($request);
        [$from, $to] = AvailabilityRange::from($request);

        return ApiResponse::data([
            'marks' => AvailabilityRange::marks($partner->id, $from, $to),
            'bookings' => PartnerBookingPresenter::rows(PartnerBookings::inRange($partner->id, $from, $to)),
            'dailyCapacity' => $partner->daily_capacity,
        ]);
    }

    /** `PUT /partner/availability/{date}` `{kind, note?, capacity?}` → 204. */
    public function update(Request $request, string $date, SetOwnAvailability $set): JsonResponse
    {
        $set(self::partner($request), $date, $request->input('kind'), $request->input('note'), $request->input('capacity'), self::actor($request));

        return ApiResponse::noContent();
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }

    private static function partner(Request $request): ServicePartner
    {
        $user = self::actor($request);
        $partner = $user->partner_id !== null ? ServicePartner::query()->find($user->partner_id) : null;
        abort_if($partner === null, 403, 'Partner workspace only.');

        return $partner;
    }
}
