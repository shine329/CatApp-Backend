<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Bookings\Actions\RequestCancellation;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/bookings/{id}/cancellation-request {reason, by}` (console
 * `requestCancellation`, bk:337–348). Executive, `bookings.manage` or
 * `bookings.confirm`. Rules and effects are the shared
 * `RequestCancellation` (by ∈ customer | partner | catapp; reason required;
 * machine: also from `disputed`).
 */
final class StaffRequestCancellation
{
    public function __invoke(Request $request, string $id, User $actor): void
    {
        DB::transaction(function () use ($request, $id, $actor): void {
            $booking = StaffBookingWrite::open($request, $id, $actor, ['bookings.manage', 'bookings.confirm'], executiveAllowed: true);
            $by = $request->input('by');
            $reason = $request->input('reason');

            RequestCancellation::handle($booking, is_string($by) ? $by : '', is_string($reason) ? $reason : '', BookingActor::staff($actor));
        });
    }
}
