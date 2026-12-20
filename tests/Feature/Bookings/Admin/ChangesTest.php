<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\AvailabilityKind;
use App\Modules\Partners\Models\PartnerAvailability;

// M3 spec § 4.1: reschedule, replace partner, change scope.

it('reschedules a confirmed booking and asks the partner to reconfirm', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $partnerUser = sourcingPartnerUser($s['partners']['catering']);
    $old = $b->dateString();
    $new = eventsDate(45);

    $res = bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/reschedule", ['date' => $new, 'time' => '18:30', 'reason' => 'Venue change'], bookingsVersion($b));
    $res->assertOk()->assertJsonPath('data.warning', null);

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::RescheduleRequested)
        ->and($b->dateString())->toBe($new)
        ->and($b->start_time)->toBe('18:30')
        ->and($b->partner_reconfirmed)->toBeFalse();
    $rev = $b->revisions()->where('kind', 'reschedule')->sole();
    expect($rev->summary)->toBe("Rescheduled to {$new} 18:30")
        ->and($rev->before['serviceDate'])->toBe($old)
        ->and($rev->reason)->toBe('Venue change')
        ->and($b->revisions()->where('kind', 'status')->sole()->reason)->toBe('Rescheduled — awaiting partner reconfirmation')
        ->and(AuditLog::query()->where('action', 'booking.rescheduled')->where('entity_id', $b->id)->exists())->toBeTrue();
    $task = bookingsTask("reconfirm-reschedule:{$b->id}");
    expect($task->priority)->toBe('high');
    $activity = ActivityEntry::query()->where('title', "{$b->reference} rescheduled to {$new}")->sole();
    expect($activity->internal)->toBeFalse()->and($activity->detail)->toBe('Venue change');
    $note = collect(bookingsOutbox('booking_confirmed', 'user'))->firstWhere('dedupe_key', "reschedule:{$b->id}:1");
    expect($note->recipient_id)->toBe($partnerUser->id)
        ->and($note->title)->toBe("Booking rescheduled: {$b->reference}")
        ->and($note->body)->toBe("New date {$new}. Please reconfirm availability.");
    $outbox = bookingsOutbox(BookingEffects::CUSTOMER_BOOKING_CHANGED, 'customer');
    expect($outbox)->toHaveCount(1)->and(json_decode($outbox[0]->payload, true)['serviceDate'])->toBe($new);
});

it('reschedules a pending booking without changing its status and warns about capacity', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $b->forceFill(['partner_reconfirmed' => true])->save();
    BookingEffects::retitleTask("confirm-booking:{$b->id}", 'Partner confirmed — confirm booking', 8);
    $new = eventsDate(40);
    PartnerAvailability::query()->create(['partner_id' => $b->partner_id, 'date' => $new, 'kind' => AvailabilityKind::Blocked]);

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/reschedule", ['date' => $new, 'reason' => 'Customer asked'], bookingsVersion($b))
        ->assertOk()->assertJsonPath('data.warning', 'The partner has blocked this date.');

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::ConfirmationPending)
        ->and($b->start_time)->toBe($s['bookings']['catering']->start_time)
        ->and($b->partner_reconfirmed)->toBeFalse()
        ->and(bookingsTask("reconfirm-reschedule:{$b->id}"))->not->toBeNull()
        ->and(bookingsTask("confirm-booking:{$b->id}")->title)->toBe("Reconfirm partner and confirm booking {$b->reference}")
        ->and(ActivityEntry::query()->where('title', "{$b->reference} rescheduled to {$new}")->value('detail'))->toBe('Customer asked');
});

it('validates a reschedule', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $post = fn (array $body) => bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/reschedule", $body, bookingsVersion($b));

    $post(['date' => eventsDate(40), 'reason' => ' '])->assertStatus(422)->assertJsonPath('message', 'A reason is required.');
    $post(['date' => '40-12-2026', 'reason' => 'x'])->assertStatus(422)->assertJsonPath('message', 'Use a date like 2026-12-31.');
    $post(['date' => eventsDate(40), 'time' => '25:00', 'reason' => 'x'])->assertStatus(422)->assertJsonPath('message', 'Use a time like 18:30.');
    $post(['date' => eventsDate(-1), 'reason' => 'x'])->assertStatus(422)->assertJsonPath('message', 'The new date is in the past.');
    bookingsAdmin($s['executive'], 'POST', "/bookings/{$b->id}/reschedule", ['date' => eventsDate(40), 'reason' => 'x'], bookingsVersion($b))->assertForbidden();

    $b = bookingsAt($b, BookingStatus::Completed);
    $post(['date' => eventsDate(40), 'reason' => 'x'])->assertStatus(409)->assertJsonPath('message', 'Completed or cancelled bookings cannot be rescheduled.');
    expect($b->refresh()->revisions()->where('kind', 'reschedule')->count())->toBe(0);
});

it('replaces the partner of a confirmed booking', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $oldPartner = $s['partners']['catering'];
    $oldUser = sourcingPartnerUser($oldPartner);
    $new = sourcingPartner('catering');
    $newUser = sourcingPartnerUser($new);
    BookingEffects::openTask($b, "replace-partner:{$b->id}", 'Replace', null, null);

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/replace-partner", ['partnerId' => strtoupper($new->id), 'partnerPayable' => 9_000_000, 'reason' => 'Old partner fell ill'], bookingsVersion($b))
        ->assertNoContent();

    $b->refresh();
    expect($b->partner_id)->toBe($new->id)
        ->and($b->partner_payable)->toBe(9_000_000)
        ->and($b->agreed_amount)->toBe(10_584_000)
        ->and($b->margin)->toBe(1_584_000)
        ->and($b->partner_reconfirmed)->toBeFalse()
        ->and($b->status)->toBe(BookingStatus::RescheduleRequested)
        ->and($b->revisions()->where('kind', 'status')->sole()->reason)->toBe('Awaiting new partner confirmation');
    $rev = $b->revisions()->where('kind', 'partner_replaced')->sole();
    expect($rev->summary)->toBe("Partner replaced: {$oldPartner->business_name} → {$new->business_name}")
        ->and($rev->before['partnerPayable'])->toBe(9_450_000)
        ->and($rev->reason)->toBe('Old partner fell ill')
        ->and(AuditLog::query()->where('action', 'booking.partner_replaced')->where('entity_id', $b->id)->exists())->toBeTrue()
        ->and(bookingsTask("replace-partner:{$b->id}"))->toBeNull();
    $notes = collect(bookingsOutbox('booking_confirmed', 'user'));
    expect($notes->firstWhere('recipient_id', $oldUser->id)->title)->toBe("Booking reassigned: {$b->reference}")
        ->and($notes->firstWhere('recipient_id', $oldUser->id)->link)->toBe('/partner/bookings')
        ->and($notes->firstWhere('recipient_id', $newUser->id)->title)->toBe("Please confirm booking {$b->reference}");
    $outbox = bookingsOutbox(BookingEffects::CUSTOMER_BOOKING_CHANGED, 'customer');
    expect($outbox)->toHaveCount(1)
        ->and(json_decode($outbox[0]->payload, true))->not->toHaveKeys(['partnerId', 'partnerName']);
});

it('asks the new partner of a pending booking', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $new = sourcingPartner('catering');

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/replace-partner", ['partnerId' => $new->id, 'partnerPayable' => 10_584_000, 'reason' => 'Better fit'], bookingsVersion($b))
        ->assertNoContent();
    expect($b->refresh()->status)->toBe(BookingStatus::PartnerConfirmationPending)
        ->and($b->margin)->toBe(0)
        ->and(bookingsTask("confirm-booking:{$b->id}")->title)->toBe("Reconfirm partner and confirm booking {$b->reference}");
});

it('validates a partner replacement', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $good = sourcingPartner('catering');
    $suspended = sourcingPartner('catering');
    $suspended->forceFill(['account_status' => AccountStatus::Suspended])->save();
    $photographer = sourcingPartner('photography');
    $post = fn (array $body) => bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/replace-partner", $body + ['partnerId' => $good->id, 'partnerPayable' => 9_000_000, 'reason' => 'x'], bookingsVersion($b));

    $post(['partnerId' => $suspended->id])->assertStatus(422)->assertJsonPath('message', 'The replacement partner must be verified and active.');
    $post(['partnerId' => 'nope'])->assertStatus(422)->assertJsonPath('message', 'The replacement partner must be verified and active.');
    $post(['partnerId' => $photographer->id])->assertStatus(422)->assertJsonPath('message', 'The replacement partner does not offer this service.');
    $post(['partnerId' => $b->partner_id])->assertStatus(422)->assertJsonPath('message', 'Choose a different partner.');
    $post(['reason' => ''])->assertStatus(422)->assertJsonPath('message', 'A reason is required.');
    $post(['partnerPayable' => 9000.5])->assertStatus(422)->assertJsonPath('message', 'Amount must be in whole paise.');
    $post(['partnerPayable' => 0])->assertStatus(422)->assertJsonPath('message', 'The partner payable must be above zero.');
    $post(['partnerPayable' => 10_584_001])->assertStatus(422)->assertJsonPath('message', 'The partner payable cannot be more than the agreed amount.');
    bookingsAdmin($s['executive'], 'POST', "/bookings/{$b->id}/replace-partner", ['partnerId' => $good->id, 'partnerPayable' => 1, 'reason' => 'x'], bookingsVersion($b))->assertForbidden();

    $b = bookingsAt($b, BookingStatus::Cancelled);
    $post([])->assertStatus(409)->assertJsonPath('message', 'This booking is closed.');
    expect($b->refresh()->partner_id)->toBe($s['partners']['catering']->id);
});

it('changes the scope and both amounts', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $partnerUser = sourcingPartnerUser($s['partners']['catering']);

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/scope", [
        'scope' => ['Dinner for 200', ' Live counter '],
        'amountDelta' => 100_000,
        'partnerPayableDelta' => 80_000,
        'reason' => 'Added a live counter',
    ], bookingsVersion($b))->assertNoContent();

    $b->refresh();
    expect($b->scope)->toBe(['Dinner for 200', 'Live counter'])
        ->and($b->agreed_amount)->toBe(10_684_000)
        ->and($b->partner_payable)->toBe(9_530_000)
        ->and($b->margin)->toBe(1_154_000)
        ->and($b->status)->toBe(BookingStatus::Confirmed);
    $rev = $b->revisions()->where('kind', 'scope_change')->sole();
    expect($rev->summary)->toBe('Scope changed (+₹1,000)')
        ->and($rev->after)->toMatchArray(['agreedAmount' => 10_684_000, 'partnerPayable' => 9_530_000])
        ->and($rev->reason)->toBe('Added a live counter')
        ->and(AuditLog::query()->where('action', 'booking.scope_changed')->where('entity_id', $b->id)->exists())->toBeTrue()
        ->and(ActivityEntry::query()->where('title', "{$b->reference}: scope changed")->value('internal'))->toBeFalse()
        ->and(collect(bookingsOutbox('booking_confirmed', 'user'))->firstWhere('recipient_id', $partnerUser->id)->title)->toBe("Booking scope changed: {$b->reference}")
        ->and(json_decode(bookingsOutbox(BookingEffects::CUSTOMER_BOOKING_CHANGED, 'customer')[0]->payload, true)['agreedAmount'])->toBe(10_684_000);

    // A scope change without an amount change; a reduction is shown with a minus sign.
    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/scope", ['scope' => ['Dinner'], 'amountDelta' => 0, 'reason' => 'Fewer items'], bookingsVersion($b))->assertNoContent();
    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/scope", ['scope' => ['Dinner'], 'amountDelta' => -50_000, 'reason' => 'Discount'], bookingsVersion($b))->assertNoContent();
    expect($b->refresh()->revisions()->where('kind', 'scope_change')->pluck('summary')->all())
        ->toBe(['Scope changed (+₹1,000)', 'Scope changed', 'Scope changed (-₹500)'])
        ->and($b->partner_payable)->toBe(9_530_000);
});

it('validates a scope change', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $post = fn (array $body) => bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/scope", $body + ['scope' => ['Dinner'], 'amountDelta' => 0, 'reason' => 'x'], bookingsVersion($b));

    $post(['reason' => ''])->assertStatus(422)->assertJsonPath('message', 'A reason is required.');
    $post(['scope' => []])->assertStatus(422)->assertJsonPath('message', 'List what the booking includes.');
    $post(['scope' => ['ok', '  ']])->assertStatus(422)->assertJsonPath('message', 'List what the booking includes.');
    $post(['amountDelta' => '100'])->assertStatus(422)->assertJsonPath('message', 'Amount must be in whole paise.');
    $post(['partnerPayableDelta' => 1.5])->assertStatus(422)->assertJsonPath('message', 'Amount must be in whole paise.');
    $post(['amountDelta' => -10_584_000])->assertStatus(422)->assertJsonPath('message', 'The agreed amount must stay above zero.');
    $post(['partnerPayableDelta' => -9_450_000])->assertStatus(422)->assertJsonPath('message', 'The partner payable must stay above zero.');
    $post(['amountDelta' => -2_000_000])->assertStatus(422)->assertJsonPath('message', 'The partner payable cannot be more than the agreed amount.');
    bookingsAdmin($s['executive'], 'POST', "/bookings/{$b->id}/scope", ['scope' => ['x'], 'amountDelta' => 0, 'reason' => 'x'], bookingsVersion($b))->assertForbidden();

    $b = bookingsAt($b, BookingStatus::Completed);
    $post([])->assertStatus(409)->assertJsonPath('message', 'This booking is closed.');
    expect($b->refresh()->agreed_amount)->toBe(10_584_000);
});
