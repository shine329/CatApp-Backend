<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Partner;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\RevisionKind;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Bookings\Support\BookingTransitions;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Shared\StateMachine\TransitionError;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /partner/bookings/{id}/progress` `{status: preparation|in_progress|completed, note?}`
 * (mock `partnerProgress`, digest § 4.2).
 *
 * `completed` only REPORTS delivery — staff confirm completion:
 *   - service date after today (IST) → 409 "You can mark the service completed on or after the event date.";
 *   - status ∉ confirmed / preparation / in progress → 409 "This booking is {status} and cannot be reported as completed.";
 *   - already reported → no-op;
 *   - sets `completed_by_partner_at` / `completion_note`; revision `note`
 *     "Partner reported the service as completed"; task
 *     `confirm-completion:{id}` "Confirm completion of {ref}" (executive, else
 *     the first manager; high, 24 h); partner activity "Partner reported {ref}
 *     completed — awaiting confirmation"; executive (else every
 *     `bookings.manage` holder) notified "Confirm completion: {ref}"; audit
 *     `booking.completion_reported`.
 *
 * `preparation` / `in_progress`: only forward from `confirmed` (or
 * `preparation` → `in_progress`); anything else is the machine's 409
 * `This booking cannot move from "{from}" to "{to}".` (the machine also lets
 * staff restore a declined cancellation, which a partner may not do).
 * Activity "Partner marked {ref} {status}"; executive notified "{ref}: {status}".
 */
final class ReportProgress
{
    public const STATUSES = ['preparation', 'in_progress', 'completed'];

    public const STATUS_INVALID = 'Choose preparation, in progress or completed.';

    public const TOO_EARLY = 'You can mark the service completed on or after the event date.';

    public const DEFAULT_REASON = 'Updated by partner';

    public function __invoke(string $id, mixed $status, mixed $note, Request $request, User $user): void
    {
        if (! is_string($status) || ! in_array($status, self::STATUSES, true)) {
            throw Errors::invalid(['status' => [self::STATUS_INVALID]], self::STATUS_INVALID);
        }
        if ($note !== null && ! is_string($note)) {
            throw Errors::invalid(['note' => ['Enter text']]);
        }
        $note = trim((string) $note);
        if (mb_strlen($note) > 1000) {
            throw Errors::invalid(['note' => ['Use at most 1000 characters']]);
        }
        $note = $note !== '' ? $note : null;

        DB::transaction(function () use ($id, $status, $note, $request, $user): void {
            [$booking] = PartnerBookingWrite::load($user, $id, $request);
            $actor = BookingActor::partner($user);
            $status === 'completed'
                ? self::reportCompleted($booking, $note, $actor, $user)
                : self::advance($booking, BookingStatus::from($status), $note, $actor, $user);
        });
    }

    private static function reportCompleted(Booking $booking, ?string $note, BookingActor $actor, User $user): void
    {
        $date = $booking->dateString();
        if ($date !== null && $date > BusinessDate::today()) {
            throw Errors::conflict(self::TOO_EARLY);
        }
        if (! in_array($booking->status, [BookingStatus::Confirmed, BookingStatus::Preparation, BookingStatus::InProgress], true)) {
            throw Errors::conflict("This booking is {$booking->status->words()} and cannot be reported as completed.");
        }
        if ($booking->completed_by_partner_at !== null) {
            return;
        }

        $now = Carbon::now();
        $booking->completed_by_partner_at = $now;
        $booking->completion_note = $note;
        $booking->save();

        BookingEffects::revision($booking, RevisionKind::Note, 'Partner reported the service as completed', null, null, $actor, $note);
        BookingEffects::openTask(
            $booking,
            "confirm-completion:{$booking->id}",
            "Confirm completion of {$booking->reference}",
            $note ?? 'Reported completed by the partner',
            BookingEffects::executiveOrManager($booking),
            Priority::High,
            24,
        );
        BookingEffects::activity($booking, "Partner reported {$booking->reference} completed — awaiting confirmation", $note, $actor);
        BookingEffects::notifyExecutive(
            $booking,
            "Confirm completion: {$booking->reference}",
            $note ?? 'The partner reported the service as completed.',
            "progress:{$booking->id}:completed",
            $user,
            managersIfNone: true,
        );
        Audit::record('booking.completion_reported', $booking, after: ['completedByPartnerAt' => $now->toIso8601ZuluString(), 'note' => $note], actor: $user, entityLabel: $booking->reference);
    }

    private static function advance(Booking $booking, BookingStatus $to, ?string $note, BookingActor $actor, User $user): void
    {
        $from = $booking->status;
        $allowed = $from === BookingStatus::Confirmed || ($from === BookingStatus::Preparation && $to === BookingStatus::InProgress);
        if (! $allowed) {
            throw new TransitionError(BookingStatus::ENTITY, $from->value, $to->value);
        }
        BookingTransitions::set($booking, $to, $note ?? self::DEFAULT_REASON, $actor);

        BookingEffects::activity($booking, "Partner marked {$booking->reference} {$to->words()}", $note, $actor);
        BookingEffects::notifyExecutive($booking, "{$booking->reference}: {$to->words()}", $note ?? '', "progress:{$booking->id}:{$to->value}", $user);
    }
}
