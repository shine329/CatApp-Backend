<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Bookings\Actions\App\SubmitChangeRequest;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ChangeRequestStatus;
use App\Modules\Bookings\Domain\ChangeRequestType;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\BookingChangeRequest;
use App\Modules\Events\Models\ActivityEntry;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

// M3 spec § 5: customer change requests (digest § 10.3 rules and messages).

function bookingsCRequest(string $token, Booking $b, array $body, array $headers = []): TestResponse
{
    return eventsApp($token, 'POST', "/bookings/{$b->id}/change-requests", $body, $headers);
}

it('files a modification request: status unchanged, version bumped, staff task, activity, audit and notification', function () {
    $s = bookingsAccepted(['catering'], ['app' => true]);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $version = $b->version;

    $data = bookingsCRequest($s['token'], $b, ['type' => 'modification', 'message' => '  Can we start at 11 am instead?  '])->assertOk()->json('data');
    $c = BookingChangeRequest::query()->where('booking_id', $b->id)->sole();
    expect($c->type)->toBe(ChangeRequestType::Modification)
        ->and($c->status)->toBe(ChangeRequestStatus::Submitted)
        ->and($c->message)->toBe('Can we start at 11 am instead?')
        ->and($c->customer_id)->toBe($s['customer']->id)
        ->and($data['id'])->toBe($b->id)
        ->and($data['status'])->toBe('modification_requested')
        ->and($data['statusMessage'])->toBe('Change requested. CatApp will confirm with the partner.')
        ->and($data['requests'])->toBe([[
            'id' => $c->id, 'type' => 'modification', 'message' => 'Can we start at 11 am instead?',
            'status' => 'submitted', 'createdAt' => $c->created_at->toIso8601ZuluString(), 'response' => null,
        ]]);

    $fresh = $b->refresh();
    expect($fresh->status)->toBe(BookingStatus::Confirmed)->and($fresh->version)->toBe($version + 1);

    $task = bookingsTask("change-request:{$c->id}");
    expect($task)->not->toBeNull()
        ->and($task->title)->toBe("Review change request for {$b->reference}")
        ->and($task->priority)->toBe('high')
        ->and($task->assignee_id)->toBe($s['executive']->id)
        ->and($task->related_type)->toBe('booking');

    $activity = ActivityEntry::query()->where('event_id', $b->event_id)->where('title', 'Booking change requested')->sole();
    expect($activity->internal)->toBeFalse()->and($activity->actor_kind)->toBe('customer')
        ->and($activity->detail)->toBe("{$b->reference}: Can we start at 11 am instead?");
    eventsApp($s['token'], 'GET', "/events/{$b->event_id}/activity")->assertOk()->assertJsonPath('data.0.actor', 'You');

    $audit = AuditLog::query()->where('action', 'booking.change_requested')->sole();
    expect($audit->actor_type)->toBe('customer')->and($audit->after['type'])->toBe('modification');

    $out = bookingsOutbox(SubmitChangeRequest::NOTIFICATION, 'user');
    expect($out)->toHaveCount(1)->and($out[0]->recipient_id)->toBe($s['executive']->id)
        ->and($out[0]->title)->toBe("Change request for {$b->reference}");
});

it('files a cancellation request: the booking moves to cancellation requested by the customer', function () {
    $s = bookingsAccepted(['catering'], ['app' => true]);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Preparation);

    bookingsCRequest($s['token'], $b, ['type' => 'cancellation', 'message' => 'The wedding is postponed.'])->assertOk()
        ->assertJsonPath('data.status', 'cancellation_requested')
        ->assertJsonPath('data.statusMessage', 'Cancellation requested. CatApp will review it against the cancellation terms.')
        ->assertJsonPath('data.requests.0.type', 'cancellation');

    $fresh = $b->refresh();
    expect($fresh->status)->toBe(BookingStatus::CancellationRequested)
        ->and($fresh->status_before_cancellation)->toBe(BookingStatus::Preparation)
        ->and($fresh->cancellation_reason)->toBe('customer: The wedding is postponed.')
        ->and($fresh->revisions()->get()->last()->reason)->toBe('customer request: The wedding is postponed.')
        ->and($fresh->revisions()->get()->last()->by_kind)->toBe('customer')
        ->and(bookingsTask("cancellation:{$b->id}"))->not->toBeNull()
        ->and(ActivityEntry::query()->where('title', "Cancellation requested for {$b->reference}")->where('internal', false)->exists())->toBeTrue()
        ->and(bookingsOutbox(SubmitChangeRequest::NOTIFICATION, 'user')[0]->title)->toBe("Cancellation request for {$b->reference}");
});

it('lets a pending booking be cancelled by request', function () {
    $s = bookingsAccepted(['catering'], ['app' => true]);
    $b = $s['bookings']['catering'];

    bookingsCRequest($s['token'], $b, ['type' => 'cancellation', 'message' => 'Found another caterer'])->assertOk()
        ->assertJsonPath('data.status', 'cancellation_requested');
    expect($b->refresh()->status_before_cancellation)->toBe(BookingStatus::ConfirmationPending);
});

it('validates the type and message', function (array $body, string $field, string $message) {
    $s = bookingsAccepted(['catering'], ['app' => true]);
    $b = $s['bookings']['catering'];

    bookingsCRequest($s['token'], $b, $body)->assertStatus(422)
        ->assertJsonPath('message', $message)
        ->assertJsonPath("errors.{$field}.0", $message);
    expect(BookingChangeRequest::query()->count())->toBe(0);
})->with([
    'no type' => [['message' => 'Please move it'], 'type', 'Choose modification or cancellation.'],
    'bad type' => [['type' => 'refund', 'message' => 'Please move it'], 'type', 'Choose modification or cancellation.'],
    'short' => [['type' => 'modification', 'message' => ' abc  '], 'message', 'Please describe your request.'],
    'missing' => [['type' => 'modification'], 'message', 'Please describe your request.'],
    'long' => [['type' => 'modification', 'message' => str_repeat('a', 1001)], 'message', 'Keep your request under 1000 characters.'],
]);

it('refuses changes to cancelled or completed bookings', function (BookingStatus $status) {
    $s = bookingsAccepted(['catering'], ['app' => true]);
    $b = bookingsAt($s['bookings']['catering'], $status);

    bookingsCRequest($s['token'], $b, ['type' => 'modification', 'message' => 'Please move it'])->assertStatus(409)
        ->assertJsonPath('message', 'This booking can no longer be changed.');
})->with([BookingStatus::Cancelled, BookingStatus::Completed]);

it('allows one open request per booking', function () {
    $s = bookingsAccepted(['catering'], ['app' => true]);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);

    bookingsCRequest($s['token'], $b, ['type' => 'modification', 'message' => 'Please move it'])->assertOk();
    bookingsCRequest($s['token'], $b, ['type' => 'cancellation', 'message' => 'Cancel it then'])->assertStatus(409)
        ->assertJsonPath('message', 'You already have a request in review for this booking.');

    // Once decided, a new request may be filed.
    BookingChangeRequest::query()->update(['status' => 'declined', 'response' => 'Not possible']);
    bookingsCRequest($s['token'], $b, ['type' => 'modification', 'message' => 'Another try'])->assertOk();
    expect(BookingChangeRequest::query()->count())->toBe(2);
});

it('refuses a request while a cancellation is already being reviewed', function () {
    $s = bookingsAccepted(['catering'], ['app' => true]);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::CancellationRequested);

    bookingsCRequest($s['token'], $b, ['type' => 'cancellation', 'message' => 'Cancel please'])->assertStatus(409)
        ->assertJsonPath('message', 'You already have a request in review for this booking.');
});

it('refuses cancelling a service in progress but accepts a change request', function () {
    $s = bookingsAccepted(['catering'], ['app' => true]);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::InProgress);

    bookingsCRequest($s['token'], $b, ['type' => 'cancellation', 'message' => 'Stop the service'])->assertStatus(409)
        ->assertJsonPath('message', 'This booking can no longer be cancelled. Contact CatApp support.');
    expect(BookingChangeRequest::query()->count())->toBe(0);
    bookingsCRequest($s['token'], $b, ['type' => 'modification', 'message' => 'Serve dessert later'])->assertOk()
        ->assertJsonPath('data.status', 'modification_requested');
});

it('checks If-Unmodified-Since-Version when sent', function () {
    $s = bookingsAccepted(['catering'], ['app' => true]);
    $b = $s['bookings']['catering'];

    bookingsCRequest($s['token'], $b, ['type' => 'modification', 'message' => 'Please move it'], ['If-Unmodified-Since-Version' => '7'])->assertStatus(409);
    bookingsCRequest($s['token'], $b, ['type' => 'modification', 'message' => 'Please move it'], ['If-Unmodified-Since-Version' => (string) $b->version])->assertOk();
});

it('replays a request sent twice with the same Idempotency-Key', function () {
    $s = bookingsAccepted(['catering'], ['app' => true]);
    $b = $s['bookings']['catering'];
    $key = ['Idempotency-Key' => (string) Str::uuid()];

    $first = bookingsCRequest($s['token'], $b, ['type' => 'modification', 'message' => 'Please move it'], $key)->assertOk()->json('data');
    $second = bookingsCRequest($s['token'], $b, ['type' => 'modification', 'message' => 'Please move it'], $key)->assertOk();
    expect($second->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($second->json('data'))->toBe($first)
        ->and(BookingChangeRequest::query()->count())->toBe(1);
});

it('hides the booking from other customers', function () {
    $s = bookingsAccepted(['catering'], ['app' => true]);
    $stranger = customerSignIn('9876500124')['token'];

    bookingsCRequest($stranger, $s['bookings']['catering'], ['type' => 'modification', 'message' => 'Please move it'])
        ->assertNotFound()->assertJsonPath('message', 'Booking not found.');
});
