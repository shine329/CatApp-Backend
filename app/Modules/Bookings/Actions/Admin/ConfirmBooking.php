<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingTransitions;
use App\Modules\Bookings\Support\CapacityConflict;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/bookings/{id}/confirm {overrideReason?}` (console
 * `confirmBooking`, bk:183–199; M3 spec § 4.1, U3). `bookings.confirm`.
 *
 *   - status not pending → 409 "Booking is already {status}.";
 *   - partner not reconfirmed → 409 "The partner has not reconfirmed
 *     availability yet. Ask the partner to confirm, or record their answer first.";
 *   - a capacity conflict without `overrideReason` → 409 "{conflict} Give a
 *     reason to confirm anyway." with `errors.override = [conflict]`.
 *
 * → `confirmed` (reason "Confirmed with exception: {override}" when a
 * conflict was overridden), then `onConfirmed`. No advance check, no settlement.
 */
final class ConfirmBooking
{
    public const NOT_RECONFIRMED = 'The partner has not reconfirmed availability yet. Ask the partner to confirm, or record their answer first.';

    public function __invoke(Request $request, string $id, User $actor): void
    {
        DB::transaction(function () use ($request, $id, $actor): void {
            $booking = StaffBookingWrite::open($request, $id, $actor, ['bookings.confirm']);
            $override = StaffBookingWrite::optionalText($request->input('overrideReason'), 'overrideReason');
            self::confirm($booking, $override, BookingActor::staff($actor));
        });
    }

    /** Shared with the status endpoint (`to = confirmed` from a pending status). */
    public static function confirm(Booking $booking, ?string $override, BookingActor $actor): void
    {
        if (! $booking->status->isPending()) {
            throw Errors::conflict("Booking is already {$booking->status->words()}.");
        }
        if (! $booking->partner_reconfirmed) {
            throw Errors::conflict(self::NOT_RECONFIRMED);
        }
        $conflict = CapacityConflict::for($booking);
        $problems = $conflict !== null ? [$conflict] : [];
        if ($problems !== [] && $override === null) {
            throw Errors::conflict(implode(' ', $problems).' Give a reason to confirm anyway.', ['override' => $problems]);
        }

        BookingTransitions::set($booking, BookingStatus::Confirmed, $problems !== [] ? "Confirmed with exception: {$override}" : null, $actor);
        BookingLifecycle::onConfirmed($booking, $actor);
    }
}
