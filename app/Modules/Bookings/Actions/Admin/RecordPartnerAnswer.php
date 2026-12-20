<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\PartnerAnswer;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/bookings/{id}/partner-answer {available, note?}` (console
 * `reconfirmPartner`, bk:138–144; M3 spec § 4.1). Executive,
 * `bookings.confirm` or `bookings.manage`.
 *
 *   - `available` not a boolean → 422 "Say whether the partner is available.";
 *   - status not `confirmation_pending`, `partner_confirmation_pending` or
 *     `reschedule_requested` → 409 "Partner reconfirmation is only needed before confirmation.".
 *
 * Effects: the shared `PartnerAnswer` (same as the partner's own answer),
 * note default "Recorded by CatApp care".
 */
final class RecordPartnerAnswer
{
    public const NOT_NEEDED = 'Partner reconfirmation is only needed before confirmation.';

    public const AVAILABLE_REQUIRED = 'Say whether the partner is available.';

    public const DEFAULT_NOTE = 'Recorded by CatApp care';

    public function __invoke(Request $request, string $id, User $actor): void
    {
        DB::transaction(function () use ($request, $id, $actor): void {
            $booking = StaffBookingWrite::open($request, $id, $actor, ['bookings.confirm', 'bookings.manage'], executiveAllowed: true);
            $available = StaffBookingWrite::bool($request->input('available'), 'available', self::AVAILABLE_REQUIRED);
            $note = StaffBookingWrite::optionalText($request->input('note'), 'note');
            if (! $booking->status->isPending() && $booking->status !== BookingStatus::RescheduleRequested) {
                throw Errors::conflict(self::NOT_NEEDED);
            }

            PartnerAnswer::apply($booking, $available, $note ?? self::DEFAULT_NOTE, BookingActor::staff($actor));
        });
    }
}
