<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Partners\Domain\AvailabilityKind;
use App\Modules\Partners\Models\PartnerAvailability;
use Illuminate\Support\Facades\DB;

// M3 spec § 4.1: confirm (U3: after the partner confirmed) and status changes.

function bookingsAdminReconfirmed(Booking $b): Booking
{
    $b->forceFill(['partner_reconfirmed' => true, 'partner_confirmed_at' => now()])->save();

    return $b->refresh();
}

it('confirms a booking the partner reconfirmed', function () {
    $s = bookingsAccepted();
    $b = bookingsAdminReconfirmed($s['bookings']['catering']);
    $partnerUser = sourcingPartnerUser($s['partners']['catering']);

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/confirm", [], bookingsVersion($b))->assertNoContent();

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::Confirmed)
        ->and($b->confirmed_at)->not->toBeNull()
        ->and($b->confirmed_by_id)->toBe($s['ops']->id)
        ->and($b->revisions()->where('kind', 'status')->sole()->summary)->toBe('confirmation pending → confirmed')
        ->and(bookingsTask("confirm-booking:{$b->id}"))->toBeNull()
        ->and(DB::table('tasks')->where('auto_key', "confirm-booking:{$b->id}")->value('status'))->toBe('done');
    $activity = ActivityEntry::query()->where('title', "Booking {$b->reference} confirmed")->sole();
    expect($activity->internal)->toBeFalse()->and($activity->detail)->toBe('Catering · ₹1,05,840');

    $notes = collect(bookingsOutbox('booking_confirmed', 'user'));
    expect($notes->firstWhere('recipient_id', $partnerUser->id)->title)->toBe("Booking confirmed: {$b->reference}")
        ->and($notes->firstWhere('recipient_id', $partnerUser->id)->body)->toBe('Catering on '.$b->dateString())
        ->and($notes->firstWhere('recipient_id', $s['executive']->id)->dedupe_key)->toBe("confirmed-exec:{$b->id}");
    $reconfirm = bookingsTask("reconfirm-event:{$b->id}");
    expect($reconfirm->title)->toBe("Reconfirm arrangements for {$b->reference}")
        ->and($reconfirm->assignee_id)->toBe($s['executive']->id);
    $outbox = bookingsOutbox(BookingEffects::CUSTOMER_BOOKING_CONFIRMED, 'customer');
    expect($outbox)->toHaveCount(1)
        ->and($outbox[0]->recipient_id)->toBe($s['customer']->id)
        ->and(json_decode($outbox[0]->payload, true)['bookingId'])->toBe($b->id);
});

it('refuses to confirm before the partner reconfirmed, twice, or without the confirm permission', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/confirm", [], bookingsVersion($b))
        ->assertStatus(409)
        ->assertJsonPath('message', 'The partner has not reconfirmed availability yet. Ask the partner to confirm, or record their answer first.');
    // The assigned executive (customer care) cannot confirm.
    bookingsAdmin($s['executive'], 'POST', "/bookings/{$b->id}/confirm", [], bookingsVersion($b))->assertForbidden();

    $confirmed = bookingsAt($b, BookingStatus::Confirmed);
    bookingsAdmin($s['ops'], 'POST', "/bookings/{$confirmed->id}/confirm", [], bookingsVersion($confirmed))
        ->assertStatus(409)->assertJsonPath('message', 'Booking is already confirmed.');
    expect(bookingsOutbox(BookingEffects::CUSTOMER_BOOKING_CONFIRMED))->toBe([]);
});

it('needs a reason to confirm over a capacity conflict', function () {
    $s = bookingsAccepted();
    $b = bookingsAdminReconfirmed($s['bookings']['catering']);
    PartnerAvailability::query()->create(['partner_id' => $b->partner_id, 'date' => $b->dateString(), 'kind' => AvailabilityKind::Blocked, 'note' => 'Holiday']);

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/confirm", ['overrideReason' => '  '], bookingsVersion($b))
        ->assertStatus(409)
        ->assertJsonPath('message', 'The partner has blocked this date. Give a reason to confirm anyway.')
        ->assertJsonPath('errors.override', ['The partner has blocked this date.']);
    expect($b->refresh()->status)->toBe(BookingStatus::ConfirmationPending);

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/confirm", ['overrideReason' => 'Partner opens for us'], bookingsVersion($b))->assertNoContent();
    expect($b->refresh()->status)->toBe(BookingStatus::Confirmed)
        ->and($b->revisions()->where('kind', 'status')->sole()->reason)->toBe('Confirmed with exception: Partner opens for us');
});

it('confirms through the status endpoint with the reason as the override', function () {
    $s = bookingsAccepted();
    $b = bookingsAdminReconfirmed($s['bookings']['catering']);
    PartnerAvailability::query()->create(['partner_id' => $b->partner_id, 'date' => $b->dateString(), 'kind' => AvailabilityKind::Blocked]);

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/status", ['to' => 'confirmed'], bookingsVersion($b))
        ->assertStatus(409)->assertJsonPath('errors.override', ['The partner has blocked this date.']);
    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/status", ['to' => 'confirmed', 'reason' => 'Agreed by phone'], bookingsVersion($b))->assertNoContent();
    expect($b->refresh()->status)->toBe(BookingStatus::Confirmed)
        ->and($b->confirmed_by_id)->toBe($s['ops']->id)
        ->and(bookingsOutbox(BookingEffects::CUSTOMER_BOOKING_CONFIRMED))->toHaveCount(1);
});

it('moves a booking along and completes it', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    BookingEffects::openTask($b, "reconfirm-event:{$b->id}", 'Reconfirm', null, null);
    BookingEffects::openTask($b, "confirm-completion:{$b->id}", 'Confirm completion', null, null);

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/status", ['to' => 'preparation', 'reason' => 'Menu tasting done'], bookingsVersion($b))->assertNoContent();
    expect($b->refresh()->status)->toBe(BookingStatus::Preparation)
        ->and(ActivityEntry::query()->where('title', "{$b->reference}: preparation")->value('internal'))->toBeTrue();
    // The executive may only complete.
    bookingsAdmin($s['executive'], 'POST', "/bookings/{$b->id}/status", ['to' => 'in_progress'], bookingsVersion($b))->assertForbidden();

    bookingsAdmin($s['executive'], 'POST', "/bookings/{$b->id}/status", ['to' => 'completed'], bookingsVersion($b))->assertNoContent();
    $b->refresh();
    expect($b->status)->toBe(BookingStatus::Completed)
        ->and($b->completed_at)->not->toBeNull()
        ->and(bookingsTask("reconfirm-event:{$b->id}"))->toBeNull()
        ->and(bookingsTask("confirm-completion:{$b->id}"))->toBeNull()
        ->and(ActivityEntry::query()->where('title', "{$b->reference}: completed")->value('internal'))->toBeFalse();
    $feedback = bookingsTask("feedback:{$b->id}");
    expect($feedback->title)->toBe("Collect customer feedback for {$b->reference}")
        ->and($feedback->assignee_id)->toBe($s['executive']->id);
    expect(bookingsOutbox(BookingEffects::CUSTOMER_SERVICE_COMPLETED, 'customer'))->toHaveCount(1)
        ->and(bookingsOutbox(BookingEffects::CUSTOMER_REVIEW_REQUEST, 'customer'))->toHaveCount(1);

    // A dispute needs a description, kept on the booking.
    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/status", ['to' => 'disputed'], bookingsVersion($b))
        ->assertStatus(422)->assertJsonPath('message', 'Describe the dispute.');
    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/status", ['to' => 'disputed', 'reason' => 'Food arrived cold'], bookingsVersion($b))->assertNoContent();
    expect($b->refresh()->status)->toBe(BookingStatus::Disputed)->and($b->dispute_reason)->toBe('Food arrived cold');
});

it('applies the status guards', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $post = fn (array $body) => bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/status", $body, bookingsVersion($b));

    $post(['to' => 'nope'])->assertStatus(422)->assertJsonPath('message', 'Choose a status.');
    $post([])->assertStatus(422)->assertJsonValidationErrors('to');
    $post(['to' => 'cancelled'])->assertStatus(409)->assertJsonPath('message', 'Use the cancellation request instead.');
    $post(['to' => 'cancellation_requested'])->assertStatus(409)->assertJsonPath('message', 'Use the cancellation request instead.');
    $post(['to' => 'confirmed'])->assertStatus(409)->assertJsonPath('message', 'This booking cannot move from "confirmed" to "confirmed".');
    $post(['to' => 'confirmation_pending'])->assertStatus(409)->assertJsonPath('message', 'This booking cannot move from "confirmed" to "confirmation pending".');

    $b = bookingsAt($b, BookingStatus::CancellationRequested);
    $post(['to' => 'confirmed'])->assertStatus(409)->assertJsonPath('message', 'Decline the cancellation request instead.');
    $post(['to' => 'preparation'])->assertStatus(409)->assertJsonPath('message', 'Decline the cancellation request instead.');

    $b = bookingsAt($b, BookingStatus::RescheduleRequested);
    $b->forceFill(['partner_reconfirmed' => false])->save();
    $post(['to' => 'confirmed'])->assertStatus(409)
        ->assertJsonPath('message', 'The partner has not reconfirmed the new arrangements yet. Ask the partner to confirm, or record their answer first.');
    $b->forceFill(['partner_reconfirmed' => true])->save();
    BookingEffects::openTask($b, "reconfirm-reschedule:{$b->id}", 'Reconfirm', null, null);
    $post(['to' => 'confirmed'])->assertNoContent();
    expect($b->refresh()->status)->toBe(BookingStatus::Confirmed)
        ->and(bookingsTask("reconfirm-reschedule:{$b->id}"))->toBeNull();

    // A manager without bookings.confirm cannot confirm a pending booking through the status endpoint.
    $pending = bookingsAdminReconfirmed(bookingsAt($b, BookingStatus::ConfirmationPending));
    $manager = staffUser(['partner_relations']);
    $manager->syncExtraPermissions(['bookings.manage']);
    bookingsAdmin($manager, 'POST', "/bookings/{$pending->id}/status", ['to' => 'confirmed'], bookingsVersion($pending))->assertForbidden();
    bookingsAdmin($manager, 'POST', "/bookings/{$pending->id}/status", ['to' => 'partner_confirmation_pending'], bookingsVersion($pending))->assertNoContent();
});
