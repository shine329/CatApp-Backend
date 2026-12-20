<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use Illuminate\Support\Facades\DB;

// M3 spec § 4.2: POST /partner/bookings/{id}/progress {status, note?} (mock partnerProgress).

it('moves a confirmed booking to preparation and then in progress', function () {
    $s = bookingsAccepted(['catering']);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);

    bookingsPartnerPost($b, 'progress', ['status' => 'preparation', 'note' => 'Menu finalised'])->assertNoContent();
    expect($b->refresh()->status)->toBe(BookingStatus::Preparation);
    $rev = $b->revisions()->get()->last();
    expect($rev->summary)->toBe('confirmed → preparation')
        ->and($rev->reason)->toBe('Menu finalised')
        ->and($rev->by_kind)->toBe('partner');

    $activity = bookingsPartnerActivity($b->id, "Partner marked {$b->reference} preparation");
    expect($activity)->not->toBeNull()
        ->and($activity->detail)->toBe('Menu finalised')
        ->and($activity->actor_kind)->toBe('partner');
    $note = collect(bookingsOutbox('booking_confirmed', 'user'))->firstWhere('dedupe_key', "progress:{$b->id}:preparation");
    expect($note->title)->toBe("{$b->reference}: preparation")
        ->and($note->recipient_id)->toBe($s['executive']->id);
    expect(DB::table('audit_logs')->where('action', 'booking.status_changed')->where('entity_id', $b->id)->count())->toBe(1);

    bookingsPartnerPost($b, 'progress', ['status' => 'in_progress'])->assertNoContent();
    expect($b->refresh()->status)->toBe(BookingStatus::InProgress)
        ->and($b->revisions()->get()->last()->reason)->toBe('Updated by partner');
});

it('refuses progress moves the partner may not make', function (BookingStatus $from, string $to, string $message) {
    $s = bookingsAccepted(['catering']);
    $b = bookingsAt($s['bookings']['catering'], $from);

    bookingsPartnerPost($b, 'progress', ['status' => $to])->assertConflict()->assertJsonPath('message', $message);
    expect($b->refresh()->status)->toBe($from);
})->with([
    'pending → preparation' => [BookingStatus::ConfirmationPending, 'preparation', 'This booking cannot move from "confirmation pending" to "preparation".'],
    'cancellation requested → preparation' => [BookingStatus::CancellationRequested, 'preparation', 'This booking cannot move from "cancellation requested" to "preparation".'],
    'in progress → preparation' => [BookingStatus::InProgress, 'preparation', 'This booking cannot move from "in progress" to "preparation".'],
    'preparation → preparation' => [BookingStatus::Preparation, 'preparation', 'This booking cannot move from "preparation" to "preparation".'],
    'reschedule requested → in progress' => [BookingStatus::RescheduleRequested, 'in_progress', 'This booking cannot move from "reschedule requested" to "in progress".'],
]);

it('reports completion for staff to confirm', function () {
    $s = bookingsAccepted(['catering'], ['date' => eventsDate(0)]);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::InProgress);

    bookingsPartnerPost($b, 'progress', ['status' => 'completed', 'note' => 'Served 250 guests'])->assertNoContent();

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::InProgress)
        ->and($b->completed_by_partner_at)->not->toBeNull()
        ->and($b->completion_note)->toBe('Served 250 guests')
        ->and($b->completed_at)->toBeNull();
    $rev = $b->revisions()->get()->last();
    expect($rev->summary)->toBe('Partner reported the service as completed')
        ->and($rev->reason)->toBe('Served 250 guests');
    $task = bookingsTask("confirm-completion:{$b->id}");
    expect($task->title)->toBe("Confirm completion of {$b->reference}")
        ->and($task->priority)->toBe('high')
        ->and($task->assignee_id)->toBe($s['executive']->id);
    $note = collect(bookingsOutbox('booking_confirmed', 'user'))->firstWhere('dedupe_key', "progress:{$b->id}:completed");
    expect($note->title)->toBe("Confirm completion: {$b->reference}")
        ->and($note->body)->toBe('Served 250 guests');
    $activity = bookingsPartnerActivity($b->id, "Partner reported {$b->reference} completed — awaiting confirmation");
    expect($activity)->not->toBeNull();
    expect(DB::table('audit_logs')->where('action', 'booking.completion_reported')->count())->toBe(1);

    // A second report is a no-op.
    $version = $b->version;
    bookingsPartnerPost($b, 'progress', ['status' => 'completed'])->assertNoContent();
    expect($b->refresh()->version)->toBe($version)
        ->and(DB::table('audit_logs')->where('action', 'booking.completion_reported')->count())->toBe(1);

    // The partner sees its report on the row.
    $row = bookingsPartner(bookingsPartnerUser($b), 'GET', '/bookings')->json('data.0');
    expect($row['completedByPartnerAt'])->not->toBeNull();
});

it('asks every manager to confirm completion when the booking has no executive', function () {
    $s = bookingsAccepted(['catering'], ['date' => eventsDate(0)]);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    DB::table('events')->where('id', $b->event_id)->update(['assigned_executive_id' => null]);
    $b->forceFill(['assigned_executive_id' => null])->save();

    bookingsPartnerPost($b, 'progress', ['status' => 'completed'])->assertNoContent();

    $notes = collect(bookingsOutbox('booking_confirmed', 'user'))->where('dedupe_key', "progress:{$b->id}:completed");
    expect($notes->pluck('recipient_id')->all())->toContain($s['ops']->id)
        ->and($notes->first()->body)->toBe('The partner reported the service as completed.')
        ->and(bookingsTask("confirm-completion:{$b->id}")->description)->toBe('Reported completed by the partner');
});

it('refuses a completion report before the event date or in the wrong status', function () {
    $s = bookingsAccepted(['catering'], ['date' => eventsDate(3)]);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    bookingsPartnerPost($b, 'progress', ['status' => 'completed'])->assertConflict()
        ->assertJsonPath('message', 'You can mark the service completed on or after the event date.');

    $t = bookingsAccepted(['catering'], ['date' => eventsDate(-1)]);
    $pending = $t['bookings']['catering'];
    bookingsPartnerPost($pending, 'progress', ['status' => 'completed'])->assertConflict()
        ->assertJsonPath('message', 'This booking is confirmation pending and cannot be reported as completed.');
    $cancelled = bookingsAt($pending, BookingStatus::CancellationRequested);
    bookingsPartnerPost($cancelled, 'progress', ['status' => 'completed'])->assertConflict()
        ->assertJsonPath('message', 'This booking is cancellation requested and cannot be reported as completed.');
});

it('validates the progress body and needs the current version', function () {
    $s = bookingsAccepted(['catering']);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $user = bookingsPartnerUser($b);

    bookingsPartnerPost($b, 'progress', ['status' => 'cancelled'])->assertUnprocessable()
        ->assertJsonPath('message', 'Choose preparation, in progress or completed.');
    bookingsPartnerPost($b, 'progress', [])->assertUnprocessable();
    bookingsPartnerPost($b, 'progress', ['status' => 'preparation', 'note' => ['x']])->assertUnprocessable();
    bookingsPartner($user, 'POST', "/bookings/{$b->id}/progress", ['status' => 'preparation'])->assertStatus(428);
    bookingsPartner($user, 'POST', "/bookings/{$b->id}/progress", ['status' => 'preparation'], ['If-Unmodified-Since-Version' => (string) ($b->version + 1)])->assertStatus(409);
    expect($b->refresh()->status)->toBe(BookingStatus::Confirmed);
});
