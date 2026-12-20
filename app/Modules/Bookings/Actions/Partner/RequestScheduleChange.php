<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Partner;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\RevisionKind;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Bookings\Support\BookingTransitions;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `POST /partner/bookings/{id}/schedule-change` `{message}` (mock
 * `partnerScheduleChange`, digest § 4.2):
 *
 *   - blank message → 422 "Describe the change you need."; over 1000 characters → 422;
 *   - cancelled or completed booking → 409 "This booking is closed." (addition:
 *     the mock accepted requests on closed bookings);
 *   - `confirmed` / `preparation` → `reschedule_requested` (reason
 *     "Partner: {message}"); other statuses keep their status and get a
 *     `note` revision "Partner requested a schedule change" (reason = message);
 *   - task `partner-schedule:{id}:{revisionCount}` "Partner requested a
 *     schedule change on {ref}" (executive, else the first manager; high,
 *     8 h); partner activity with the same title; audit
 *     `booking.schedule_change_requested`.
 */
final class RequestScheduleChange
{
    public const MESSAGE_REQUIRED = 'Describe the change you need.';

    public const CLOSED = 'This booking is closed.';

    public function __invoke(string $id, mixed $message, Request $request, User $user): void
    {
        $message = is_string($message) ? trim($message) : '';
        if ($message === '') {
            throw Errors::invalid(['message' => [self::MESSAGE_REQUIRED]], self::MESSAGE_REQUIRED);
        }
        if (mb_strlen($message) > 1000) {
            throw Errors::invalid(['message' => ['Use at most 1000 characters']]);
        }

        DB::transaction(function () use ($id, $message, $request, $user): void {
            [$booking] = PartnerBookingWrite::load($user, $id, $request);
            if (! $booking->status->isActive()) {
                throw Errors::conflict(self::CLOSED);
            }
            $actor = BookingActor::partner($user);
            $from = $booking->status;
            if ($from === BookingStatus::Confirmed || $from === BookingStatus::Preparation) {
                BookingTransitions::set($booking, BookingStatus::RescheduleRequested, "Partner: {$message}", $actor);
            } else {
                BookingEffects::revision($booking, RevisionKind::Note, 'Partner requested a schedule change', null, null, $actor, $message);
            }

            $title = "Partner requested a schedule change on {$booking->reference}";
            $count = $booking->revisions()->count();
            BookingEffects::openTask($booking, "partner-schedule:{$booking->id}:{$count}", $title, $message, BookingEffects::executiveOrManager($booking), Priority::High, 8);
            BookingEffects::activity($booking, $title, $message, $actor);
            Audit::record('booking.schedule_change_requested', $booking, before: ['status' => $from->value], after: ['status' => $booking->status->value], reason: $message, actor: $user, entityLabel: $booking->reference);
        });
    }
}
