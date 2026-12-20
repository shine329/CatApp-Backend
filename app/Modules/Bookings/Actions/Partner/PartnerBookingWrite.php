<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Partner;

use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Support\BookingAccess;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Shared\Http\Concurrency\VersionCheck;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The common start of every partner booking write (spec § 4, § 4.2): the
 * signed-in user must belong to a partner (403 "Partner workspace only."),
 * the booking must be the partner's (404 "Booking not found.", locked FOR
 * UPDATE) and `If-Unmodified-Since-Version` is required (428 missing,
 * 409 stale). Call inside the action's transaction.
 */
final class PartnerBookingWrite
{
    /** @return array{0: Booking, 1: ServicePartner} */
    public static function load(User $user, string $id, Request $request): array
    {
        $partner = self::partner($user);
        $booking = BookingAccess::forPartner($user, $id, lock: true);
        VersionCheck::assert($request, $booking, required: true);

        return [$booking, $partner];
    }

    public static function partner(User $user): ServicePartner
    {
        $partner = $user->partner_id !== null ? ServicePartner::query()->find($user->partner_id) : null;
        if ($partner === null) {
            throw new HttpException(403, 'Partner workspace only.');
        }

        return $partner;
    }
}
