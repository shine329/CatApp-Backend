<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Partner;

use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\PartnerAnswer;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `POST /partner/bookings/{id}/confirm` `{available, note?}` (mock
 * `partnerConfirm` + `applyPartnerAnswer`, spec § 4.1 "Record partner
 * answer" rules for the partner's own answer):
 *
 *   - `available` not a boolean → 422; note longer than 1000 → 422;
 *   - already reconfirmed and available again → no-op (204, no version bump);
 *   - status ∉ {confirmation pending, partner confirmation pending,
 *     reschedule requested, confirmed} → 409 "This booking does not need your confirmation.";
 *   - not available with a blank note → 422 "Tell CatApp why you cannot do it.".
 *
 * The answer itself is the shared `PartnerAnswer::apply()` (same rules as
 * staff recording it): available reconfirms, moves
 * `partner_confirmation_pending` → `confirmation_pending` and
 * `reschedule_requested` → `confirmed`, retitles `confirm-booking:{id}`
 * (never confirms — staff do, user decision U3) and completes an open
 * `replace-partner:{id}`; not available resets the reconfirmation, opens
 * `replace-partner:{id}` and notifies the executive. Reason / note for an
 * available answer without a note: "Confirmed by the partner in the partner
 * workspace". Audit `booking.partner_answered`.
 */
final class ConfirmAvailability
{
    public const NOT_NEEDED = 'This booking does not need your confirmation.';

    public const WHY = 'Tell CatApp why you cannot do it.';

    public const DEFAULT_NOTE = 'Confirmed by the partner in the partner workspace';

    private const ANSWERABLE = ['confirmation_pending', 'partner_confirmation_pending', 'reschedule_requested', 'confirmed'];

    public function __invoke(string $id, mixed $available, mixed $note, Request $request, User $user): void
    {
        if (! is_bool($available)) {
            throw Errors::invalid(['available' => ['Choose whether you are available']], 'Choose whether you are available.');
        }
        if ($note !== null && ! is_string($note)) {
            throw Errors::invalid(['note' => ['Enter text']]);
        }
        $note = trim((string) $note);
        if (mb_strlen($note) > 1000) {
            throw Errors::invalid(['note' => ['Use at most 1000 characters']]);
        }

        DB::transaction(function () use ($id, $available, $note, $request, $user): void {
            [$booking] = PartnerBookingWrite::load($user, $id, $request);
            if ($available && $booking->partner_reconfirmed) {
                return;
            }
            if (! in_array($booking->status->value, self::ANSWERABLE, true)) {
                throw Errors::conflict(self::NOT_NEEDED);
            }
            if (! $available && $note === '') {
                throw Errors::invalid(['note' => [self::WHY]], self::WHY);
            }

            PartnerAnswer::apply($booking, $available, $available && $note === '' ? self::DEFAULT_NOTE : $note, BookingActor::partner($user));
        });
    }
}
