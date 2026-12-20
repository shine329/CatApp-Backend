<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions;

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Bookings\Support\BookingTransitions;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Support\Errors;
use Illuminate\Support\Facades\DB;

/**
 * Request cancellation (digest § 4.2 `requestCancellation`, spec § 4.1):
 * shared by staff (`/admin/bookings/{id}/cancellation-request`), partners and
 * the customer's cancellation change request (`by = customer`).
 *
 *   - `$by` ∉ customer | partner | catapp → 422 "Choose who asked for the cancellation.";
 *   - blank reason → 422 "A reason is required.";
 *   - the machine decides the rest (in progress, completed, cancelled and an
 *     open request cannot; disputed can, spec § 9.2) → 409 transition message.
 *
 * Effects: `status_before_cancellation` = current status; → `cancellation_requested`
 * (revision reason "{by} request: {reason}"); `cancellation_reason` =
 * "{by}: {reason}"; task `cancellation:{id}` "Decide cancellation request
 * {ref}" for the first `bookings.manage` holder (high, 24 h);
 * customer-visible activity "Cancellation requested for {ref}".
 *
 * The caller has locked the booking and checked access, permission and
 * `If-Unmodified-Since-Version`.
 */
final class RequestCancellation
{
    public const BY = ['customer', 'partner', 'catapp'];

    public const BY_INVALID = 'Choose who asked for the cancellation.';

    public const REASON_REQUIRED = 'A reason is required.';

    public static function handle(Booking $booking, string $by, string $reason, BookingActor $actor): void
    {
        if (! in_array($by, self::BY, true)) {
            throw Errors::invalid(['by' => [self::BY_INVALID]], self::BY_INVALID);
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw Errors::invalid(['reason' => [self::REASON_REQUIRED]], self::REASON_REQUIRED);
        }
        if (mb_strlen($reason) > 1000) {
            throw Errors::invalid(['reason' => ['Use at most 1000 characters']]);
        }

        DB::transaction(function () use ($booking, $by, $reason, $actor): void {
            $from = $booking->status;
            $booking->status_before_cancellation = $from;
            $booking->cancellation_reason = "{$by}: {$reason}";
            BookingTransitions::set($booking, BookingStatus::CancellationRequested, "{$by} request: {$reason}", $actor);

            BookingEffects::openTask(
                $booking,
                "cancellation:{$booking->id}",
                "Decide cancellation request {$booking->reference}",
                "{$by}: {$reason}",
                BookingEffects::firstHolder('bookings.manage'),
                Priority::High,
                24,
            );
            BookingEffects::activity($booking, "Cancellation requested for {$booking->reference}", null, $actor, customerVisible: true);
        });
    }
}
