<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Events\Support\AutoTasks;
use Illuminate\Support\Facades\DB;

// M3 spec § 4.2: POST /partner/bookings/{id}/confirm {available, note?} (mock partnerConfirm / applyPartnerAnswer).

it('records the partner\'s availability without confirming the booking', function () {
    $s = bookingsAccepted(['catering']);
    $b = $s['bookings']['catering'];
    $user = bookingsPartnerUser($b);

    bookingsPartnerPost($b, 'confirm', ['available' => true])->assertNoContent();

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::ConfirmationPending)
        ->and($b->partner_reconfirmed)->toBeTrue()
        ->and($b->partner_confirmed_at)->not->toBeNull()
        ->and($b->confirmed_at)->toBeNull()
        ->and($b->version)->toBe(2);

    $task = bookingsTask("confirm-booking:{$b->id}");
    expect($task->title)->toBe("Partner confirmed — confirm booking {$b->reference}");

    $activity = bookingsPartnerActivity($b->id, "{$s['partners']['catering']->business_name} reconfirmed availability for {$b->reference}");
    expect($activity)->not->toBeNull()
        ->and($activity->detail)->toBe('Confirmed by the partner in the partner workspace')
        ->and($activity->actor_kind)->toBe('partner')
        ->and((bool) $activity->internal)->toBeTrue();

    $audit = DB::table('audit_logs')->where('action', 'booking.partner_answered')->first();
    expect($audit)->not->toBeNull()
        ->and($audit->actor_id)->toBe($user->id);

    // Answering "available" again is a no-op.
    bookingsPartnerPost($b, 'confirm', ['available' => true])->assertNoContent();
    expect($b->refresh()->version)->toBe(2);
});

it('moves partner confirmation pending back to confirmation pending', function () {
    $s = bookingsAccepted(['catering']);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::PartnerConfirmationPending);

    bookingsPartnerPost($b, 'confirm', ['available' => true, 'note' => 'All good'])->assertNoContent();

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::ConfirmationPending)
        ->and($b->partner_reconfirmed)->toBeTrue();
    $rev = $b->revisions()->get()->last();
    expect($rev->summary)->toBe('partner confirmation pending → confirmation pending')
        ->and($rev->reason)->toBe('All good')
        ->and($rev->by_kind)->toBe('partner');
});

it('opens the confirm task when none is open', function () {
    $s = bookingsAccepted(['catering']);
    $b = $s['bookings']['catering'];
    app(AutoTasks::class)->complete("confirm-booking:{$b->id}", 'test');

    bookingsPartnerPost($b, 'confirm', ['available' => true])->assertNoContent();
    $task = bookingsTask("confirm-booking:{$b->id}");
    expect($task->title)->toBe("Partner confirmed — confirm booking {$b->reference}")
        ->and($task->priority)->toBe('high');
});

it('confirms new arrangements after a reschedule', function () {
    $s = bookingsAccepted(['catering']);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::RescheduleRequested);
    $b->forceFill(['partner_reconfirmed' => false])->save();
    app(AutoTasks::class)->open("reconfirm-reschedule:{$b->id}", 'Reconfirm', null, $b->event_id, ['type' => 'booking', 'id' => $b->id, 'label' => $b->reference], null);

    bookingsPartnerPost($b, 'confirm', ['available' => true])->assertNoContent();

    expect($b->refresh()->status)->toBe(BookingStatus::Confirmed)
        ->and($b->partner_reconfirmed)->toBeTrue()
        ->and(bookingsTask("reconfirm-reschedule:{$b->id}"))->toBeNull()
        ->and(bookingsOutbox('bookingConfirmed', 'customer'))->toBe([]);
});

it('records that the partner is not available', function () {
    $s = bookingsAccepted(['catering']);
    $b = $s['bookings']['catering'];
    $partner = $s['partners']['catering'];

    bookingsPartnerPost($b, 'confirm', ['available' => false])->assertUnprocessable()
        ->assertJsonPath('message', 'Tell CatApp why you cannot do it.')
        ->assertJsonPath('errors.note.0', 'Tell CatApp why you cannot do it.');
    bookingsPartnerPost($b, 'confirm', ['available' => false, 'note' => '   '])->assertUnprocessable();

    bookingsPartnerPost($b, 'confirm', ['available' => false, 'note' => 'Kitchen closed that week'])->assertNoContent();

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::ConfirmationPending)
        ->and($b->partner_reconfirmed)->toBeFalse();
    $rev = $b->revisions()->get()->last();
    expect($rev->kind->value)->toBe('note')
        ->and($rev->summary)->toBe("{$partner->business_name} is NOT available")
        ->and($rev->reason)->toBe('Kitchen closed that week');

    $task = bookingsTask("replace-partner:{$b->id}");
    expect($task->title)->toBe("Partner unavailable — replace partner for {$b->reference}")
        ->and($task->priority)->toBe('urgent')
        ->and($task->assignee_id)->toBe($s['executive']->id);

    $note = bookingsOutbox('partner_response', 'user');
    expect($note)->toHaveCount(1)
        ->and($note[0]->recipient_id)->toBe($s['executive']->id)
        ->and($note[0]->title)->toBe("Partner unavailable: {$b->reference}")
        ->and($note[0]->body)->toBe('Kitchen closed that week');

    $activity = bookingsPartnerActivity($b->id, "{$partner->business_name} cannot do {$b->reference}");
    expect($activity)->not->toBeNull();
});

it('withdraws an earlier yes when the partner later says no', function () {
    $s = bookingsAccepted(['catering']);
    $b = $s['bookings']['catering'];
    bookingsPartnerPost($b, 'confirm', ['available' => true])->assertNoContent();
    bookingsPartnerPost($b, 'confirm', ['available' => false, 'note' => 'Double booked'])->assertNoContent();

    expect($b->refresh()->partner_reconfirmed)->toBeFalse()
        ->and($b->partner_confirmed_at)->toBeNull()
        ->and(bookingsTask("replace-partner:{$b->id}"))->not->toBeNull();

    // Saying yes again closes the replace-partner task (shared PartnerAnswer).
    bookingsPartnerPost($b, 'confirm', ['available' => true])->assertNoContent();
    expect($b->refresh()->partner_reconfirmed)->toBeTrue()
        ->and(bookingsTask("replace-partner:{$b->id}"))->toBeNull();
});

it('refuses bookings that do not need the partner\'s answer', function (BookingStatus $status) {
    $s = bookingsAccepted(['catering']);
    $b = bookingsAt($s['bookings']['catering'], $status);
    $b->forceFill(['partner_reconfirmed' => false])->save();

    bookingsPartnerPost($b, 'confirm', ['available' => true])->assertConflict()
        ->assertJsonPath('message', 'This booking does not need your confirmation.');
})->with([
    'preparation' => BookingStatus::Preparation,
    'in progress' => BookingStatus::InProgress,
    'completed' => BookingStatus::Completed,
    'cancelled' => BookingStatus::Cancelled,
    'cancellation requested' => BookingStatus::CancellationRequested,
    'disputed' => BookingStatus::Disputed,
]);

it('validates the body and needs the current version', function () {
    $s = bookingsAccepted(['catering']);
    $b = $s['bookings']['catering'];
    $user = bookingsPartnerUser($b);

    bookingsPartnerPost($b, 'confirm', [])->assertUnprocessable()->assertJsonPath('errors.available.0', 'Choose whether you are available');
    bookingsPartnerPost($b, 'confirm', ['available' => 'yes'])->assertUnprocessable();
    bookingsPartnerPost($b, 'confirm', ['available' => true, 'note' => str_repeat('a', 1001)])->assertUnprocessable()->assertJsonPath('errors.note.0', 'Use at most 1000 characters');

    bookingsPartner($user, 'POST', "/bookings/{$b->id}/confirm", ['available' => true])->assertStatus(428);
    bookingsPartner($user, 'POST', "/bookings/{$b->id}/confirm", ['available' => true], ['If-Unmodified-Since-Version' => '9'])->assertStatus(409);
    expect(Booking::query()->findOrFail($b->id)->partner_reconfirmed)->toBeFalse();
});
