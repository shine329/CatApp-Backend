<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ChangeRequestStatus;
use App\Modules\Bookings\Domain\RevisionKind;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingTransitions;
use App\Modules\Events\Domain\EventStatus;
use App\Shared\StateMachine\StateMachine;
use App\Shared\StateMachine\TransitionError;
use Illuminate\Support\Facades\DB;

// M3 spec § 4: the booking machine, exactly as tabled (plus cancellation_requested → disputed).

/** @return array<string, list<string>> */
function bookingsMachineTable(): array
{
    return [
        'confirmation_pending' => ['partner_confirmation_pending', 'confirmed', 'cancellation_requested', 'cancelled'],
        'partner_confirmation_pending' => ['confirmation_pending', 'confirmed', 'cancellation_requested', 'cancelled'],
        'confirmed' => ['preparation', 'in_progress', 'reschedule_requested', 'cancellation_requested', 'disputed', 'completed'],
        'preparation' => ['in_progress', 'reschedule_requested', 'cancellation_requested', 'disputed', 'completed'],
        'in_progress' => ['completed', 'disputed'],
        'completed' => ['disputed'],
        'reschedule_requested' => ['confirmed', 'cancellation_requested', 'cancelled'],
        'cancellation_requested' => ['confirmed', 'preparation', 'reschedule_requested', 'partner_confirmation_pending', 'confirmation_pending', 'disputed', 'cancelled'],
        'disputed' => ['confirmed', 'completed', 'cancellation_requested'],
        'cancelled' => [],
    ];
}

it('allows exactly the tabled transitions', function () {
    $table = bookingsMachineTable();
    expect(array_keys($table))->toEqualCanonicalizing(array_map(fn (BookingStatus $s) => $s->value, BookingStatus::cases()));
    foreach (BookingStatus::cases() as $from) {
        foreach (BookingStatus::cases() as $to) {
            expect(StateMachine::can($from, $to))->toBe(in_array($to->value, $table[$from->value], true), "{$from->value} → {$to->value}");
        }
    }
});

it('derives the status sets', function () {
    expect(BookingStatus::activeValues())->not->toContain('cancelled')->not->toContain('completed')->toHaveCount(8)
        ->and(BookingStatus::capacityValues())->toBe(['confirmation_pending', 'partner_confirmation_pending', 'confirmed', 'preparation', 'in_progress', 'reschedule_requested'])
        ->and(BookingStatus::Completed->confirmedLike())->toBeTrue()
        ->and(BookingStatus::RescheduleRequested->confirmedLike())->toBeFalse()
        ->and(BookingStatus::Disputed->capacityHolding())->toBeFalse()
        ->and(BookingStatus::InProgress->capacityHolding())->toBeTrue()
        ->and(BookingStatus::Disputed->isActive())->toBeTrue()
        ->and(BookingStatus::Cancelled->isActive())->toBeFalse()
        ->and(BookingStatus::PartnerConfirmationPending->isPending())->toBeTrue()
        ->and(BookingStatus::PartnerConfirmationPending->label())->toBe('Partner to confirm')
        ->and(ChangeRequestStatus::openValues())->toBe(['submitted', 'in_review'])
        ->and(StateMachine::can(ChangeRequestStatus::InReview, ChangeRequestStatus::Submitted))->toBeFalse()
        ->and(StateMachine::can(ChangeRequestStatus::Submitted, ChangeRequestStatus::Declined))->toBeTrue();
});

it('writes a status revision and audit entry and refreshes the event on every change', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $ops = $s['ops'];

    BookingTransitions::set($b, BookingStatus::Confirmed, 'Partner confirmed by phone', BookingActor::staff($ops));

    $b->refresh();
    $rev = $b->revisions()->where('kind', RevisionKind::Status->value)->sole();
    expect($b->status)->toBe(BookingStatus::Confirmed)
        ->and($b->version)->toBe(2)
        ->and($rev->summary)->toBe('confirmation pending → confirmed')
        ->and($rev->before)->toBe(['status' => 'confirmation_pending'])
        ->and($rev->after)->toBe(['status' => 'confirmed'])
        ->and($rev->reason)->toBe('Partner confirmed by phone')
        ->and($rev->by_kind)->toBe('staff')
        ->and($rev->by_name)->toBe('Omar Operations');
    $audit = DB::table('audit_logs')->where('action', 'booking.status_changed')->sole();
    expect(json_decode((string) $audit->before, true))->toBe(['status' => 'confirmation_pending'])
        ->and(json_decode((string) $audit->after, true))->toBe(['status' => 'confirmed'])
        ->and($audit->reason)->toBe('Partner confirmed by phone')
        ->and($audit->actor_id)->toBe($ops->id)
        ->and($s['event']->refresh()->status_internal)->not->toBe(EventStatus::BookingConfirmationPending);
});

it('refuses an illegal move with the console message and changes nothing', function () {
    $b = bookingsAccepted()['bookings']['catering'];

    expect(fn () => BookingTransitions::set($b, BookingStatus::Completed, null, BookingActor::system()))
        ->toThrow(TransitionError::class, 'This booking cannot move from "confirmation pending" to "completed".');
    expect($b->refresh()->status)->toBe(BookingStatus::ConfirmationPending)
        ->and($b->revisions()->count())->toBe(1);

    $cancelled = bookingsAt($b, BookingStatus::Cancelled);
    expect(fn () => BookingTransitions::set($cancelled, BookingStatus::Confirmed, null, BookingActor::system()))
        ->toThrow(TransitionError::class, 'This booking cannot move from "cancelled" to "confirmed".');
});
