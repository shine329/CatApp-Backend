<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/bookings/{id}/request-partner-confirmation` (console
 * `askPartnerToConfirm`, bk:170–176). Executive, `bookings.confirm` or
 * `bookings.manage`.
 *
 *   - closed (cancelled / completed) → 409 "This booking is closed.";
 *   - already reconfirmed → 409 "The partner has already reconfirmed.".
 */
final class AskPartnerToConfirm
{
    public const ALREADY = 'The partner has already reconfirmed.';

    public function __invoke(Request $request, string $id, User $actor): void
    {
        DB::transaction(function () use ($request, $id, $actor): void {
            $booking = StaffBookingWrite::open($request, $id, $actor, ['bookings.confirm', 'bookings.manage'], executiveAllowed: true);
            if (! $booking->status->isActive()) {
                throw Errors::conflict(StaffBookingWrite::CLOSED);
            }
            if ($booking->partner_reconfirmed) {
                throw Errors::conflict(self::ALREADY);
            }
            BookingLifecycle::requestPartnerConfirmation($booking, BookingActor::staff($actor));
        });
    }
}
