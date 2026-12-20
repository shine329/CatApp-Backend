<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\BookingChangeRequest;
use App\Modules\Bookings\Support\BookingAccess;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Concurrency\VersionCheck;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The start of a staff change-request write, in the caller's transaction:
 * the request and its booking (both locked; 404 "Change request not found."
 * when either is missing or the booking's event is out of scope).
 *
 * A change request is part of its booking (it is shown in the booking
 * detail and has no version of its own), so `If-Unmodified-Since-Version`
 * carries the BOOKING's version and every change-request write moves it.
 * The permission (`bookings.manage`) is checked by the route.
 */
final class ChangeRequestWrite
{
    /** @return array{0: BookingChangeRequest, 1: Booking} */
    public static function open(Request $request, string $id, User $user): array
    {
        $bookingId = strlen($id) === 26 ? BookingChangeRequest::query()->whereKey(strtolower($id))->value('booking_id') : null;
        if (! is_string($bookingId)) {
            throw self::notFound();
        }
        try {
            $booking = BookingAccess::forStaff($user, $bookingId, lock: true);
        } catch (HttpException) {
            throw self::notFound();
        }
        $change = BookingChangeRequest::query()->whereKey(strtolower($id))->lockForUpdate()->first();
        if ($change === null) {
            throw self::notFound();
        }
        VersionCheck::assert($request, $booking, required: true);

        return [$change, $booking];
    }

    public static function notFound(): HttpException
    {
        return new HttpException(404, BookingChangeRequest::NOT_FOUND);
    }
}
