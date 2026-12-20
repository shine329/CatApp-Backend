<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use Illuminate\Support\Facades\DB;

// M3 spec § 4.2: POST /partner/bookings/{id}/schedule-change {message} (mock partnerScheduleChange).

it('turns a confirmed booking into a reschedule request', function (BookingStatus $from) {
    $s = bookingsAccepted(['catering']);
    $b = bookingsAt($s['bookings']['catering'], $from);

    bookingsPartnerPost($b, 'schedule-change', ['message' => 'Can we start at 7 pm?'])->assertNoContent();

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::RescheduleRequested);
    $rev = $b->revisions()->get()->last();
    expect($rev->summary)->toBe("{$from->words()} → reschedule requested")
        ->and($rev->reason)->toBe('Partner: Can we start at 7 pm?');

    $count = $b->revisions()->count();
    $task = bookingsTask("partner-schedule:{$b->id}:{$count}");
    expect($task->title)->toBe("Partner requested a schedule change on {$b->reference}")
        ->and($task->description)->toBe('Can we start at 7 pm?')
        ->and($task->priority)->toBe('high')
        ->and($task->assignee_id)->toBe($s['executive']->id);
    $activity = bookingsPartnerActivity($b->id, "Partner requested a schedule change on {$b->reference}");
    expect($activity)->not->toBeNull()
        ->and($activity->actor_kind)->toBe('partner');
    expect(DB::table('audit_logs')->where('action', 'booking.schedule_change_requested')->count())->toBe(1);
})->with([
    'confirmed' => BookingStatus::Confirmed,
    'preparation' => BookingStatus::Preparation,
]);

it('keeps other statuses and records a note', function () {
    $s = bookingsAccepted(['catering']);
    $b = $s['bookings']['catering'];

    bookingsPartnerPost($b, 'schedule-change', ['message' => 'Need an earlier slot'])->assertNoContent();
    bookingsPartnerPost($b, 'schedule-change', ['message' => 'Or a later one'])->assertNoContent();

    expect($b->refresh()->status)->toBe(BookingStatus::ConfirmationPending);
    $revs = $b->revisions()->get();
    expect($revs->last()->summary)->toBe('Partner requested a schedule change')
        ->and($revs->last()->reason)->toBe('Or a later one');
    // One task per request.
    expect(DB::table('tasks')->where('auto_key', 'like', "partner-schedule:{$b->id}:%")->count())->toBe(2);
});

it('refuses blank messages and closed bookings', function () {
    $s = bookingsAccepted(['catering']);
    $b = $s['bookings']['catering'];
    $user = bookingsPartnerUser($b);

    bookingsPartnerPost($b, 'schedule-change', ['message' => '  '])->assertUnprocessable()
        ->assertJsonPath('message', 'Describe the change you need.')
        ->assertJsonPath('errors.message.0', 'Describe the change you need.');
    bookingsPartnerPost($b, 'schedule-change', [])->assertUnprocessable();
    bookingsPartnerPost($b, 'schedule-change', ['message' => str_repeat('a', 1001)])->assertUnprocessable();
    bookingsPartner($user, 'POST', "/bookings/{$b->id}/schedule-change", ['message' => 'Move it'])->assertStatus(428);

    foreach ([BookingStatus::Completed, BookingStatus::Cancelled] as $status) {
        $closed = bookingsAt($b, $status);
        bookingsPartnerPost($closed, 'schedule-change', ['message' => 'Move it'])->assertConflict()
            ->assertJsonPath('message', 'This booking is closed.');
    }
});
