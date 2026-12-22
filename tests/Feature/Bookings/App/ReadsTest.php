<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ChangeRequestStatus;
use App\Modules\Bookings\Domain\ChangeRequestType;
use App\Modules\Bookings\Http\App\AppBookingPresenter;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\BookingChangeRequest;
use App\Modules\Events\Models\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// M3 spec § 5: customer booking reads, app shape (digest § 2.9), status mapping (§ 4.4).

const BOOKINGS_C_KEYS = [
    'id', 'reference', 'eventId', 'serviceRequestId', 'serviceCategoryId', 'proposalId', 'source', 'partner',
    'packageName', 'agreedAmount', 'status', 'serviceDate', 'startTime', 'location', 'payments', 'paymentNote',
    'termsAndConditions', 'cancellationTerms', 'inclusions', 'requests', 'createdAt', 'confirmedAt', 'completedAt',
    'reviewId', 'statusMessage', 'version',
];

/** A booking accepted in the app; returns the scenario. */
function bookingsCScenario(array $services = ['catering'], array $options = []): array
{
    return bookingsAccepted($services, ['app' => true, 'date' => eventsDate(40), 'location' => 'Kochi', ...$options]);
}

function bookingsCChange(Booking $b, ChangeRequestType $type, ChangeRequestStatus $status = ChangeRequestStatus::Submitted): BookingChangeRequest
{
    $c = new BookingChangeRequest;
    $c->forceFill(['booking_id' => $b->id, 'customer_id' => $b->customer_id, 'type' => $type, 'message' => 'Please move it', 'status' => $status])->save();

    return $c;
}

it('lists the event bookings in the app shape without payments or partner contact', function () {
    $s = bookingsCScenario(['catering', 'photography']);
    $b = $s['bookings']['catering'];
    $partner = $s['partners']['catering'];

    $list = eventsApp($s['token'], 'GET', "/events/{$s['event']->id}/bookings")->assertOk()->json('data');
    expect($list)->toHaveCount(2);
    $row = collect($list)->firstWhere('id', $b->id);
    expect(array_keys($row))->toBe(BOOKINGS_C_KEYS)
        ->and($row)->toMatchArray([
            'reference' => $b->reference,
            'eventId' => $s['event']->id,
            'serviceRequestId' => $b->service_request_id,
            'serviceCategoryId' => 'catering',
            'proposalId' => $s['proposal']->id,
            'packageName' => 'Classic sadya',
            'agreedAmount' => 10_584_000,
            'status' => 'pending_confirmation',
            'serviceDate' => eventsDate(40),
            'location' => 'Kochi',
            'payments' => [],
            'paymentNote' => 'CatApp will share payment details with you.',
            'inclusions' => ['Service staff'],
            'requests' => [],
            'confirmedAt' => null,
            'completedAt' => null,
            'reviewId' => null,
            'statusMessage' => 'CatApp is confirming availability and booking details.',
            'version' => 1,
        ])
        ->and($row['partner'])->toBe([
            'partnerId' => $partner->id,
            'displayName' => $partner->business_name,
            'logoUrl' => null,
            'verified' => true,
            'rating' => $partner->rating_avg !== null ? (float) $partner->rating_avg : null,
            'reviewCount' => $partner->rating_count,
        ])
        ->and($row['cancellationTerms'])->toBeString()->not->toBe('');

    $one = eventsApp($s['token'], 'GET', "/bookings/{$b->id}")->assertOk()->json('data');
    expect($one)->toBe($row);
});

it('reads terms from the pinned quotation version, with the fallback text when none were shared', function () {
    $s = bookingsCScenario();
    $b = $s['bookings']['catering'];
    // Versions are append-only: pin the booking to new versions with the wanted terms.
    $pin = function (string $terms, string $cancellation) use ($b): void {
        $row = (array) DB::table('quotation_versions')->where('quotation_id', $b->quotation_id)->orderByDesc('version')->first();
        $content = json_decode($row['content'], true);
        $content['terms'] = $terms;
        $content['cancellationTerms'] = $cancellation;
        $version = $row['version'] + 1;
        DB::table('quotation_versions')->insert([...$row, 'id' => strtolower((string) Str::ulid()), 'version' => $version, 'content' => json_encode($content)]);
        DB::table('bookings')->where('id', $b->id)->update(['quotation_version' => $version]);
    };

    $pin("- Staff in uniform\n\n2. Setup two hours before", 'Full refund up to 30 days before.');
    eventsApp($s['token'], 'GET', "/bookings/{$b->id}")->assertOk()
        ->assertJsonPath('data.termsAndConditions', ['Staff in uniform', 'Setup two hours before'])
        ->assertJsonPath('data.cancellationTerms', 'Full refund up to 30 days before.');

    $pin('', '  ');
    eventsApp($s['token'], 'GET', "/bookings/{$b->id}")->assertOk()
        ->assertJsonPath('data.termsAndConditions', [])
        ->assertJsonPath('data.cancellationTerms', AppBookingPresenter::NO_CANCELLATION_TERMS);
});

it('maps every booking status to the customer status and message', function (BookingStatus $status, string $code, string $message) {
    $s = bookingsCScenario();
    $b = bookingsAt($s['bookings']['catering'], $status);

    $data = eventsApp($s['token'], 'GET', "/bookings/{$b->id}")->assertOk()->json('data');
    expect($data['status'])->toBe($code)->and($data['statusMessage'])->toBe($message);
    if ($status->confirmedLike()) {
        expect($data['confirmedAt'])->not->toBeNull();
    }
})->with([
    'confirmation pending' => [BookingStatus::ConfirmationPending, 'pending_confirmation', AppBookingPresenter::MSG_PENDING],
    'partner confirmation pending' => [BookingStatus::PartnerConfirmationPending, 'pending_confirmation', AppBookingPresenter::MSG_PENDING],
    'confirmed' => [BookingStatus::Confirmed, 'confirmed', 'Confirmed by CatApp.'],
    'preparation' => [BookingStatus::Preparation, 'confirmed', 'Confirmed by CatApp.'],
    'in progress' => [BookingStatus::InProgress, 'confirmed', 'Confirmed by CatApp.'],
    'disputed' => [BookingStatus::Disputed, 'confirmed', "We're looking into it."],
    'reschedule requested' => [BookingStatus::RescheduleRequested, 'modification_requested', AppBookingPresenter::MSG_RESCHEDULE],
    'cancellation requested' => [BookingStatus::CancellationRequested, 'cancellation_requested', 'Cancellation requested. CatApp will review it against the cancellation terms.'],
    'cancelled' => [BookingStatus::Cancelled, 'cancelled', AppBookingPresenter::MSG_CANCELLED],
    'completed' => [BookingStatus::Completed, 'completed', AppBookingPresenter::MSG_COMPLETED],
]);

it('shows an open modification request on a confirmed booking as modification requested', function () {
    $s = bookingsCScenario();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $c = bookingsCChange($b, ChangeRequestType::Modification, ChangeRequestStatus::InReview);

    eventsApp($s['token'], 'GET', "/bookings/{$b->id}")->assertOk()
        ->assertJsonPath('data.status', 'modification_requested')
        ->assertJsonPath('data.statusMessage', 'Change requested. CatApp will confirm with the partner.')
        ->assertJsonPath('data.requests.0', [
            'id' => $c->id, 'type' => 'modification', 'message' => 'Please move it', 'status' => 'in_review',
            'createdAt' => $c->created_at->toIso8601ZuluString(), 'response' => null,
        ]);

    // Decided requests no longer change the status; the response is shown.
    $c->forceFill(['status' => ChangeRequestStatus::Declined, 'response' => 'The partner is fully booked.'])->save();
    eventsApp($s['token'], 'GET', "/bookings/{$b->id}")->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.requests.0.status', 'declined')
        ->assertJsonPath('data.requests.0.response', 'The partner is fully booked.');
});

it('keeps a pending booking pending while a modification request is open (mobile mock)', function () {
    $s = bookingsCScenario();
    $b = $s['bookings']['catering'];
    bookingsCChange($b, ChangeRequestType::Modification);

    eventsApp($s['token'], 'GET', "/bookings/{$b->id}")->assertOk()
        ->assertJsonPath('data.status', 'pending_confirmation')
        ->assertJsonPath('data.statusMessage', 'Change requested. CatApp will confirm with the partner.');
});

it('gives viewers a reduced partner snapshot and no review link', function () {
    $s = bookingsCScenario();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Completed);
    $partner = $s['partners']['catering'];

    $viewer = AppBookingPresenter::booking($b, owner: false);
    expect($viewer['partner'])->toBe(['partnerId' => $partner->id, 'displayName' => $partner->business_name, 'verified' => true])
        ->and($viewer['payments'])->toBe([])
        ->and($viewer['reviewId'])->toBeNull();
});

it('hides other customers\' bookings and events', function () {
    $s = bookingsCScenario();
    $b = $s['bookings']['catering'];
    $stranger = customerSignIn('9876500123')['token'];

    eventsApp($stranger, 'GET', "/bookings/{$b->id}")->assertNotFound()->assertJsonPath('message', 'Booking not found.');
    eventsApp($stranger, 'GET', "/events/{$s['event']->id}/bookings")->assertNotFound()->assertJsonPath('message', 'Event not found.');
    eventsApp($s['token'], 'GET', '/bookings/'.strtolower((string) Str::ulid()))->assertNotFound()->assertJsonPath('message', 'Booking not found.');
    eventsApp($s['token'], 'GET', '/bookings/nope')->assertNotFound();
});

it('returns an empty list for an event without bookings', function () {
    $app = sourcingAppCustomer();
    $event = sourcingVerifiedEvent(['catering'], ['customer' => $app['customer']]);
    expect(Event::query()->whereKey($event->id)->value('customer_id'))->toBe($app['customer']->id);

    eventsApp($app['token'], 'GET', "/events/{$event->id}/bookings")->assertOk()->assertExactJson(['data' => []]);
});

it('returns the created bookings with an app acceptance (additive bookings[])', function () {
    $app = sourcingAppCustomer();
    $sc = sourcingScenario(['catering', 'photography'], true, ['customer' => $app['customer']]);
    $proposal = $sc['proposal'];

    $res = eventsApp($app['token'], 'POST', "/proposals/{$proposal->id}/decision", ['kind' => 'accept', 'packageId' => 'pkg-1'], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertOk()->json('data');
    $ids = Booking::query()->where('event_id', $sc['event']->id)->orderBy('reference')->pluck('id')->all();
    expect(array_keys($res))->toBe(['proposal', 'decision', 'bookings'])
        ->and(array_column($res['bookings'], 'id'))->toBe($ids)
        ->and($res['bookings'][0]['status'])->toBe('pending_confirmation')
        ->and(array_keys($res['bookings'][0]))->toBe(BOOKINGS_C_KEYS);
});

it('returns no bookings for a non-acceptance decision', function () {
    $app = sourcingAppCustomer();
    $sc = sourcingScenario(['catering'], true, ['customer' => $app['customer']]);

    eventsApp($app['token'], 'POST', "/proposals/{$sc['proposal']->id}/decision", ['kind' => 'clarify', 'message' => 'Is the menu vegetarian?'], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('data.bookings', []);
});
