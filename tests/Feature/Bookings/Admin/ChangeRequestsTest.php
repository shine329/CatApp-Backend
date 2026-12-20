<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Bookings\Actions\RequestCancellation;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ChangeRequestStatus;
use App\Modules\Bookings\Domain\ChangeRequestType;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\BookingChangeRequest;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Events\Models\ActivityEntry;
use Illuminate\Support\Facades\DB;

// M3 spec § 4.3 / § 5 (U5): staff review customer change requests.

function bookingsAdminChange(Booking $b, ChangeRequestType $type, string $message = 'Please move us to the evening'): BookingChangeRequest
{
    $c = new BookingChangeRequest;
    $c->forceFill(['booking_id' => $b->id, 'customer_id' => $b->customer_id, 'type' => $type, 'message' => $message])->save();

    return $c->refresh();
}

it('lists change requests of visible bookings', function () {
    $s = bookingsAccepted(['catering', 'photography']);
    $cat = $s['bookings']['catering'];
    $photo = bookingsAt($s['bookings']['photography'], BookingStatus::Confirmed);
    $open = bookingsAdminChange($cat, ChangeRequestType::Modification);
    $done = bookingsAdminChange($photo, ChangeRequestType::Modification, 'Earlier start');
    $done->forceFill(['status' => ChangeRequestStatus::Declined, 'response' => 'Not possible'])->save();

    $rows = bookingsAdmin($s['executive'], 'GET', '/booking-change-requests')->assertOk()->assertJsonPath('meta.total', 2)->json('data');
    $row = collect($rows)->firstWhere('id', $open->id);
    expect($row)->toMatchArray([
        'bookingId' => $cat->id,
        'customerId' => $cat->customer_id,
        'type' => 'modification',
        'message' => 'Please move us to the evening',
        'status' => 'submitted',
        'response' => null,
        'bookingReference' => $cat->reference,
        'bookingStatus' => 'confirmation_pending',
        'bookingVersion' => 1,
        'eventId' => $s['event']->id,
        'eventReference' => $s['event']->reference,
        'eventName' => $s['event']->name,
        'customerName' => $s['customer']->name,
        'serviceCategoryId' => 'catering',
        'serviceName' => 'Catering',
        'partnerId' => $cat->partner_id,
        'partnerName' => $s['partners']['catering']->business_name,
    ]);

    $ids = fn (string $q): array => collect(bookingsAdmin($s['ops'], 'GET', '/booking-change-requests'.$q)->assertOk()->json('data'))->pluck('id')->all();
    expect($ids('?status=submitted,in_review'))->toBe([$open->id])
        ->and($ids('?status[]=declined'))->toBe([$done->id])
        ->and($ids('?bookingId='.$photo->id))->toBe([$done->id])
        ->and($ids('?type=cancellation'))->toBe([])
        ->and($ids('?search='.urlencode($cat->reference)))->toBe([$open->id]);
    bookingsAdmin($s['ops'], 'GET', '/booking-change-requests?status=nope')->assertStatus(422);
    bookingsAdmin($s['ops'], 'GET', '/booking-change-requests?sort=nope')->assertStatus(422);

    bookingsAdmin(sourcingExecutive('Other Exec'), 'GET', '/booking-change-requests')->assertOk()->assertJsonPath('meta.total', 0);
    bookingsAdmin(staffUser([]), 'GET', '/booking-change-requests')->assertForbidden();
});

it('starts the review of a change request', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $c = bookingsAdminChange($b, ChangeRequestType::Modification);

    bookingsAdmin($s['ops'], 'POST', "/booking-change-requests/{$c->id}/start-review", [], bookingsVersion($b))->assertNoContent();

    expect($c->refresh()->status)->toBe(ChangeRequestStatus::InReview)
        ->and($b->refresh()->version)->toBe(2)
        ->and($b->status)->toBe(BookingStatus::ConfirmationPending)
        ->and(AuditLog::query()->where('action', 'booking.change_request_review_started')->where('entity_id', $c->id)->exists())->toBeTrue()
        ->and(ActivityEntry::query()->where('title', "Reviewing the customer's modification request for {$b->reference}")->value('internal'))->toBeTrue();

    bookingsAdmin($s['ops'], 'POST', "/booking-change-requests/{$c->id}/start-review", [], bookingsVersion($b))
        ->assertStatus(409)->assertJsonPath('message', 'This change request cannot move from "in review" to "in review".');
    // The executive (customer care) cannot review requests.
    bookingsAdmin($s['executive'], 'POST', "/booking-change-requests/{$c->id}/start-review", [], bookingsVersion($b))->assertForbidden();
});

it('approves a modification request without changing the booking', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $c = bookingsAdminChange($b, ChangeRequestType::Modification);
    BookingEffects::openTask($b, "change-request:{$c->id}", "Review change request for {$b->reference}", null, null);
    $before = $b->version;

    bookingsAdmin($s['ops'], 'POST', "/booking-change-requests/{$c->id}/decision", ['approve' => true, 'response' => ' We will move it to 7 pm. '], bookingsVersion($b))
        ->assertNoContent();

    $c->refresh();
    expect($c->status)->toBe(ChangeRequestStatus::Approved)
        ->and($c->response)->toBe('We will move it to 7 pm.')
        ->and($c->decided_by_id)->toBe($s['ops']->id)
        ->and($c->decided_at)->not->toBeNull()
        ->and($b->refresh()->status)->toBe(BookingStatus::Confirmed)
        ->and($b->version)->toBe($before + 1)
        ->and(bookingsTask("change-request:{$c->id}"))->toBeNull()
        ->and(AuditLog::query()->where('action', 'booking.change_request_decided')->where('entity_id', $c->id)->value('after'))->toMatchArray(['status' => 'approved', 'type' => 'modification']);
    $activity = ActivityEntry::query()->where('title', "Change request for {$b->reference} approved")->sole();
    expect($activity->internal)->toBeFalse()->and($activity->detail)->toBe('We will move it to 7 pm.');
    $outbox = bookingsOutbox(BookingEffects::CUSTOMER_BOOKING_CHANGED, 'customer');
    expect($outbox)->toHaveCount(1)
        ->and($outbox[0]->title)->toBe("Your request for {$b->reference} was approved")
        ->and($outbox[0]->body)->toBe('We will move it to 7 pm.')
        ->and(json_decode($outbox[0]->payload, true)['changeRequestId'])->toBe($c->id);

    bookingsAdmin($s['ops'], 'POST', "/booking-change-requests/{$c->id}/decision", ['approve' => false, 'response' => 'x'], bookingsVersion($b))
        ->assertStatus(409)->assertJsonPath('message', 'This request was already decided.');
});

it('decides a customer cancellation request as the booking cancellation', function () {
    $s = bookingsAccepted(['catering', 'photography']);
    $cat = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $photo = bookingsAt($s['bookings']['photography'], BookingStatus::Preparation);
    $approve = bookingsAdminChange($cat, ChangeRequestType::Cancellation, 'Guests cancelled');
    RequestCancellation::handle($cat, 'customer', 'Guests cancelled', BookingActor::customer($s['customer']));
    $decline = bookingsAdminChange($photo, ChangeRequestType::Cancellation, 'Found another photographer');
    RequestCancellation::handle($photo, 'customer', 'Found another photographer', BookingActor::customer($s['customer']));

    bookingsAdmin($s['ops'], 'POST', "/booking-change-requests/{$approve->id}/decision", ['approve' => true, 'response' => 'Cancelled at no charge.'], bookingsVersion($cat))
        ->assertNoContent();
    expect($cat->refresh()->status)->toBe(BookingStatus::Cancelled)
        ->and($approve->refresh()->status)->toBe(ChangeRequestStatus::Approved)
        ->and($approve->response)->toBe('Cancelled at no charge.')
        ->and(DB::table('tasks')->where('auto_key', "cancellation:{$cat->id}")->value('status'))->toBe('done');

    bookingsAdmin($s['ops'], 'POST', "/booking-change-requests/{$decline->id}/decision", ['approve' => false, 'response' => 'The photographer is already paid for travel.'], bookingsVersion($photo))
        ->assertNoContent();
    expect($photo->refresh()->status)->toBe(BookingStatus::Preparation)
        ->and($decline->refresh()->status)->toBe(ChangeRequestStatus::Declined)
        ->and(bookingsOutbox(BookingEffects::CUSTOMER_BOOKING_CHANGED, 'customer'))->toHaveCount(2);
});

it('answers a cancellation request whose booking no longer waits for a decision', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $c = bookingsAdminChange($b, ChangeRequestType::Cancellation);

    bookingsAdmin($s['ops'], 'POST', "/booking-change-requests/{$c->id}/decision", ['approve' => false, 'response' => 'Please call us first.'], bookingsVersion($b))
        ->assertNoContent();
    expect($c->refresh()->status)->toBe(ChangeRequestStatus::Declined)
        ->and($b->refresh()->status)->toBe(BookingStatus::Confirmed)
        ->and(ActivityEntry::query()->where('title', "Cancellation request for {$b->reference} declined")->value('internal'))->toBeFalse();
});

it('validates a change request decision', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $c = bookingsAdminChange($b, ChangeRequestType::Modification);
    $post = fn (array $body, array $headers = []) => bookingsAdmin($s['ops'], 'POST', "/booking-change-requests/{$c->id}/decision", $body, $headers ?: bookingsVersion($b));

    $post(['approve' => 'no', 'response' => 'x'])->assertStatus(422)->assertJsonPath('message', 'Choose whether to approve the request.');
    $post(['approve' => true, 'response' => '  '])->assertStatus(422)->assertJsonPath('message', 'Write a reply for the customer.');
    $post(['approve' => true, 'response' => str_repeat('x', 1001)])->assertStatus(422)->assertJsonValidationErrors('response');
    $post(['approve' => true, 'response' => 'x'], ['If-Unmodified-Since-Version' => '7'])->assertStatus(409)->assertJsonPath('currentVersion', 1);
    $post(['approve' => true, 'response' => 'x'], ['X-None' => '1'])->assertStatus(428);

    bookingsAdmin($s['ops'], 'POST', '/booking-change-requests/01JZZZZZZZZZZZZZZZZZZZZZZZ/decision', ['approve' => true, 'response' => 'x'], bookingsVersion($b))
        ->assertNotFound()->assertJsonPath('message', 'Change request not found.');
    $other = staffUser(['customer_care']);
    $other->syncExtraPermissions(['bookings.manage']);
    bookingsAdmin($other, 'POST', "/booking-change-requests/{$c->id}/decision", ['approve' => true, 'response' => 'x'], bookingsVersion($b))
        ->assertNotFound()->assertJsonPath('message', 'Change request not found.');
    expect($c->refresh()->status)->toBe(ChangeRequestStatus::Submitted);
});
