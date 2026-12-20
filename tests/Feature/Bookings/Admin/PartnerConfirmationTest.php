<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Events\Models\ActivityEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// M3 spec § 4.1: ask the partner to confirm, record the partner's answer.

it('asks the partner to reconfirm (assigned executive)', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $partnerUser = sourcingPartnerUser($s['partners']['catering']);

    bookingsAdmin($s['executive'], 'POST', "/bookings/{$b->id}/request-partner-confirmation", [], bookingsVersion($b))->assertNoContent();

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::PartnerConfirmationPending)
        ->and($b->version)->toBe(2)
        ->and($b->revisions()->where('kind', 'status')->sole()->summary)->toBe('confirmation pending → partner confirmation pending')
        ->and($b->revisions()->where('kind', 'status')->sole()->reason)->toBe('Partner asked to reconfirm')
        ->and(AuditLog::query()->where('action', 'booking.status_changed')->where('entity_id', $b->id)->exists())->toBeTrue();
    $note = collect(bookingsOutbox('booking_confirmed', 'user'))->firstWhere('recipient_id', $partnerUser->id);
    expect($note->title)->toBe("Please confirm booking {$b->reference}")
        ->and($note->body)->toBe('Catering on '.$b->dateString())
        ->and($note->dedupe_key)->toBe("confirm-request:{$b->id}")
        ->and($note->link)->toBe("/partner/bookings/{$b->id}")
        ->and(ActivityEntry::query()->where('title', "Asked partner to reconfirm {$b->reference}")->value('internal'))->toBeTrue();

    // Asking again keeps the status (no new revision) and is not a duplicate notification.
    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/request-partner-confirmation", [], bookingsVersion($b))->assertNoContent();
    expect($b->refresh()->status)->toBe(BookingStatus::PartnerConfirmationPending)
        ->and(collect(bookingsOutbox('booking_confirmed', 'user'))->where('recipient_id', $partnerUser->id)->where('dedupe_key', "confirm-request:{$b->id}"))->toHaveCount(1);
});

it('refuses to ask when the partner already reconfirmed or the booking is closed', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $b->forceFill(['partner_reconfirmed' => true])->save();

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/request-partner-confirmation", [], bookingsVersion($b))
        ->assertStatus(409)->assertJsonPath('message', 'The partner has already reconfirmed.');

    $closed = bookingsAt($b, BookingStatus::Cancelled);
    bookingsAdmin($s['ops'], 'POST', "/bookings/{$closed->id}/request-partner-confirmation", [], bookingsVersion($closed))
        ->assertStatus(409)->assertJsonPath('message', 'This booking is closed.');
});

it('limits asking and recording answers to the executive, confirmers and managers', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];

    // partner_relations sees every event and bookings but cannot drive them.
    $relations = staffUser(['partner_relations']);
    bookingsAdmin($relations, 'POST', "/bookings/{$b->id}/request-partner-confirmation", [], bookingsVersion($b))
        ->assertForbidden()->assertJsonPath('message', 'You do not have permission to do this.');
    bookingsAdmin($relations, 'POST', "/bookings/{$b->id}/partner-answer", ['available' => true], bookingsVersion($b))->assertForbidden();
    // Another executive cannot see the booking at all.
    bookingsAdmin(sourcingExecutive('Other Exec'), 'POST', "/bookings/{$b->id}/partner-answer", ['available' => true], bookingsVersion($b))
        ->assertNotFound()->assertJsonPath('message', 'Booking not found.');
    expect($b->refresh()->version)->toBe(1);
});

it('records that the partner is available without confirming the booking', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::PartnerConfirmationPending);

    bookingsAdmin($s['executive'], 'POST', "/bookings/{$b->id}/partner-answer", ['available' => true, 'note' => 'Called the owner'], bookingsVersion($b))
        ->assertNoContent();

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::ConfirmationPending)
        ->and($b->partner_reconfirmed)->toBeTrue()
        ->and($b->partner_confirmed_at)->not->toBeNull()
        ->and($b->confirmed_at)->toBeNull()
        ->and($b->revisions()->where('kind', 'status')->get()->last()->summary)->toBe('partner confirmation pending → confirmation pending')
        ->and(AuditLog::query()->where('action', 'booking.partner_answered')->where('entity_id', $b->id)->exists())->toBeTrue();
    $task = bookingsTask("confirm-booking:{$b->id}");
    expect($task->title)->toBe("Partner confirmed — confirm booking {$b->reference}")
        ->and(abs(Carbon::parse($task->due_at)->diffInMinutes(Carbon::now()->addHours(8))))->toBeLessThan(2);
    $activity = ActivityEntry::query()->where('title', "{$s['partners']['catering']->business_name} reconfirmed availability for {$b->reference}")->sole();
    expect($activity->detail)->toBe('Called the owner')->and($activity->internal)->toBeTrue();

    // Without a note the default note is used; recording again from confirmation pending keeps the status.
    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/partner-answer", ['available' => true], bookingsVersion($b))->assertNoContent();
    expect($b->refresh()->status)->toBe(BookingStatus::ConfirmationPending)
        ->and(ActivityEntry::query()->where('detail', 'Recorded by CatApp care')->exists())->toBeTrue();
});

it('confirms a rescheduled booking when the partner reconfirms the new arrangements', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::RescheduleRequested);
    $b->forceFill(['partner_reconfirmed' => false])->save();
    BookingEffects::openTask($b, "reconfirm-reschedule:{$b->id}", 'Reconfirm', null, null);

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/partner-answer", ['available' => true], bookingsVersion($b))->assertNoContent();

    expect($b->refresh()->status)->toBe(BookingStatus::Confirmed)
        ->and($b->partner_reconfirmed)->toBeTrue()
        ->and(bookingsTask("reconfirm-reschedule:{$b->id}"))->toBeNull()
        ->and(DB::table('tasks')->where('auto_key', "reconfirm-reschedule:{$b->id}")->value('status'))->toBe('done');
});

it('records that the partner cannot do it', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $b->forceFill(['partner_reconfirmed' => true, 'partner_confirmed_at' => now()])->save();
    $partner = $s['partners']['catering']->business_name;

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/partner-answer", ['available' => false, 'note' => 'Kitchen closed for renovation'], bookingsVersion($b))
        ->assertNoContent();

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::ConfirmationPending)
        ->and($b->partner_reconfirmed)->toBeFalse()
        ->and($b->version)->toBe(3)
        ->and(AuditLog::query()->where('action', 'booking.partner_answered')->where('entity_id', $b->id)->value('after'))
        ->toEqualCanonicalizing(['available' => false, 'note' => 'Kitchen closed for renovation']);
    $rev = $b->revisions()->where('kind', 'note')->sole();
    expect($rev->summary)->toBe("{$partner} is NOT available")->and($rev->reason)->toBe('Kitchen closed for renovation');
    $task = bookingsTask("replace-partner:{$b->id}");
    expect($task->title)->toBe("Partner unavailable — replace partner for {$b->reference}")
        ->and($task->priority)->toBe('urgent')
        ->and($task->assignee_id)->toBe($s['executive']->id)
        ->and(abs(Carbon::parse($task->due_at)->diffInMinutes(Carbon::now()->addHours(4))))->toBeLessThan(2)
        ->and(bookingsTask("confirm-booking:{$b->id}")->title)->toBe("Reconfirm partner and confirm booking {$b->reference}");
    $note = collect(bookingsOutbox('partner_response', 'user'))->firstWhere('recipient_id', $s['executive']->id);
    expect($note->title)->toBe("Partner unavailable: {$b->reference}")
        ->and($note->link)->toBe("/app/bookings/{$b->id}")
        ->and(ActivityEntry::query()->where('title', "{$partner} cannot do {$b->reference}")->value('internal'))->toBeTrue();
});

it('validates the partner answer', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/partner-answer", ['available' => 'yes'], bookingsVersion($b))
        ->assertStatus(422)->assertJsonPath('message', 'Say whether the partner is available.')->assertJsonValidationErrors('available');
    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/partner-answer", ['available' => true, 'note' => str_repeat('x', 1001)], bookingsVersion($b))
        ->assertStatus(422)->assertJsonValidationErrors('note');

    $confirmed = bookingsAt($b, BookingStatus::Confirmed);
    bookingsAdmin($s['ops'], 'POST', "/bookings/{$confirmed->id}/partner-answer", ['available' => true], bookingsVersion($confirmed))
        ->assertStatus(409)->assertJsonPath('message', 'Partner reconfirmation is only needed before confirmation.');
});
