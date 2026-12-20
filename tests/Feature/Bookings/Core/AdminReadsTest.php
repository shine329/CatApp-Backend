<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ChangeRequestStatus;
use App\Modules\Bookings\Domain\ChangeRequestType;
use App\Modules\Bookings\Domain\ReviewSource;
use App\Modules\Bookings\Models\BookingChangeRequest;
use App\Modules\Bookings\Models\Review;
use App\Modules\Partners\Domain\AvailabilityKind;
use App\Modules\Partners\Models\PartnerAvailability;

// M3 spec § 4.3: GET /admin/bookings and /admin/bookings/{id}.

it('lists visible bookings as rows, with finance figures only for finance viewers', function () {
    $s = bookingsAccepted(['catering', 'photography'], ['date' => eventsDate(20)]);
    $cat = $s['bookings']['catering'];

    $rows = bookingsAdmin($s['ops'], 'GET', '/bookings')->assertOk()->assertJsonPath('meta.total', 2)->json('data');
    $row = collect($rows)->firstWhere('id', $cat->id);
    expect($row)->toMatchArray([
        'reference' => $cat->reference,
        'eventId' => $s['event']->id,
        'eventReference' => $s['event']->reference,
        'eventName' => $s['event']->name,
        'customerName' => $s['customer']->name,
        'serviceCategoryId' => 'catering',
        'serviceName' => 'Catering',
        'partnerId' => $s['partners']['catering']->id,
        'partnerName' => $s['partners']['catering']->business_name,
        'serviceDate' => eventsDate(20),
        'location' => 'Kochi',
        'agreedAmount' => 10_584_000,
        'status' => 'confirmation_pending',
        'partnerReconfirmed' => false,
        'partnerPayable' => 9_450_000,
        'margin' => 1_134_000,
        'version' => 1,
    ])->and($row['executive']['id'])->toBe($s['executive']->id)
        ->and($row)->not->toHaveKeys(['advanceRequired', 'amountPaid', 'outstanding']);

    // The assigned executive (customer care) sees the event's bookings without finance figures.
    $execRows = bookingsAdmin($s['executive'], 'GET', '/bookings')->assertOk()->json('data');
    expect($execRows)->toHaveCount(2)
        ->and($execRows[0])->not->toHaveKeys(['partnerPayable', 'margin']);

    // Another executive sees nothing; a user without booking or event permissions is refused.
    $other = sourcingExecutive('Other Exec');
    bookingsAdmin($other, 'GET', '/bookings')->assertOk()->assertJsonPath('meta.total', 0);
    bookingsAdmin(staffUser([]), 'GET', '/bookings')->assertForbidden();
});

it('filters and searches the list', function () {
    $a = bookingsAccepted(['catering', 'photography'], ['date' => eventsDate(20)]);
    $cat = bookingsAt($a['bookings']['catering'], BookingStatus::Confirmed);
    $photo = $a['bookings']['photography'];
    $ops = $a['ops'];
    $ids = fn (string $q): array => collect(bookingsAdmin($ops, 'GET', '/bookings'.$q)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

    expect($ids('?status=confirmed'))->toBe([$cat->id])
        ->and($ids('?status=confirmed,confirmation_pending'))->toHaveCount(2)
        ->and($ids('?partnerId='.$photo->partner_id))->toBe([$photo->id])
        ->and($ids('?serviceCategoryId=photography'))->toBe([$photo->id])
        ->and($ids('?eventId='.$a['event']->id))->toHaveCount(2)
        ->and($ids('?dateFrom='.eventsDate(21)))->toBe([])
        ->and($ids('?dateFrom='.eventsDate(20).'&dateTo='.eventsDate(20)))->toHaveCount(2)
        ->and($ids('?executiveId='.$a['executive']->id))->toHaveCount(2)
        ->and($ids('?executiveId='.$ops->id))->toBe([])
        ->and($ids('?search='.urlencode($cat->reference)))->toBe([$cat->id])
        ->and($ids('?search='.urlencode($a['partners']['photography']->business_name)))->toBe([$photo->id]);

    bookingsAdmin($ops, 'GET', '/bookings?dateFrom=20-12-2026')->assertStatus(422)->assertJsonValidationErrors('dateFrom');
    bookingsAdmin($ops, 'GET', '/bookings?sort=nope')->assertStatus(422);
    bookingsAdmin($ops, 'GET', '/bookings?sort=reference&dir=desc')->assertOk();
});

it('shows the booking detail with history, change requests, review and permissions', function () {
    $s = bookingsAccepted(['catering'], ['date' => eventsDate(25)]);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Completed);
    $cr = new BookingChangeRequest;
    $cr->forceFill(['booking_id' => $b->id, 'customer_id' => $b->customer_id, 'type' => ChangeRequestType::Modification, 'message' => 'Please add 20 plates.', 'status' => ChangeRequestStatus::Declined, 'response' => 'Not possible.'])->save();
    $review = new Review;
    $review->forceFill(['booking_id' => $b->id, 'partner_id' => $b->partner_id, 'event_id' => $b->event_id, 'customer_id' => $b->customer_id, 'source' => ReviewSource::Customer, 'rating' => 5, 'text' => 'Lovely food', 'care_rating' => 4])->save();

    $d = bookingsAdmin($s['ops'], 'GET', "/bookings/{$b->id}")->assertOk()->json('data');

    expect($d['booking'])->toMatchArray([
        'id' => $b->id, 'reference' => $b->reference, 'status' => 'completed', 'agreedAmount' => 10_584_000,
        'partnerPayable' => 9_450_000, 'margin' => 1_134_000, 'packageName' => 'Classic sadya', 'scope' => ['Service staff'],
        'partnerAvailabilityReconfirmed' => true, 'acceptedLineId' => $b->accepted_line_id, 'documents' => [], 'version' => $b->version,
    ])->and($d['booking']['revisions'][0])->toMatchArray(['kind' => 'created', 'byKind' => 'customer'])
        ->and($d['booking'])->not->toHaveKeys(['payments', 'advanceRequired', 'commission'])
        ->and($d['row']['id'])->toBe($b->id)
        ->and($d['event'])->toMatchArray(['id' => $s['event']->id, 'reference' => $s['event']->reference, 'date' => eventsDate(25), 'guestCount' => 250])
        ->and($d['customer'])->toMatchArray(['id' => $s['customer']->id, 'name' => $s['customer']->name])
        ->and($d['customer'])->toHaveKey('phone')
        ->and($d['partner'])->toMatchArray(['id' => $b->partner_id, 'businessName' => $s['partners']['catering']->business_name])
        ->and($d['quotationVersion'])->toMatchArray(['packageName' => 'Classic sadya', 'version' => 1])
        ->and($d['serviceRequirements'])->toHaveKeys(['answers', 'notes', 'schema'])
        ->and($d['conflict'])->toBeNull()
        ->and($d['permissions'])->toBe(['confirm' => true, 'manage' => true, 'seeFinance' => true])
        ->and($d['changeRequests'])->toHaveCount(1)
        ->and($d['changeRequests'][0])->toMatchArray(['type' => 'modification', 'status' => 'declined', 'response' => 'Not possible.'])
        ->and($d['review'])->toMatchArray(['rating' => 5, 'text' => 'Lovely food', 'source' => 'customer', 'careRating' => 4, 'verified' => true, 'customerName' => $s['customer']->name])
        ->and($d)->not->toHaveKeys(['payments', 'settlement', 'refunds']);
});

it('hides finance and contact fields by permission and 404s out-of-scope bookings', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];

    $d = bookingsAdmin($s['executive'], 'GET', "/bookings/{$b->id}")->assertOk()->json('data');
    expect($d['booking'])->not->toHaveKeys(['partnerPayable', 'margin'])
        ->and($d['row'])->not->toHaveKeys(['partnerPayable', 'margin'])
        ->and($d['permissions'])->toBe(['confirm' => false, 'manage' => false, 'seeFinance' => false])
        ->and($d['customer'])->toHaveKey('phone');

    $finance = staffUser(['accounts']);
    $fd = bookingsAdmin($finance, 'GET', "/bookings/{$b->id}")->assertOk()->json('data');
    expect($fd['booking'])->toHaveKeys(['partnerPayable', 'margin'])
        ->and($fd['customer'])->not->toHaveKeys(['phone', 'email']);

    bookingsAdmin(sourcingExecutive('Other Exec'), 'GET', "/bookings/{$b->id}")->assertNotFound()->assertJsonPath('message', 'Booking not found.');
    bookingsAdmin($s['ops'], 'GET', '/bookings/01JZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound()->assertJsonPath('message', 'Booking not found.');
    bookingsAdmin($s['ops'], 'GET', '/bookings/nope')->assertNotFound();
});

it('reports a capacity conflict on the detail', function () {
    $s = bookingsAccepted(['catering'], ['date' => eventsDate(30)]);
    $b = $s['bookings']['catering'];
    PartnerAvailability::query()->create(['partner_id' => $b->partner_id, 'date' => eventsDate(30), 'kind' => AvailabilityKind::Blocked, 'note' => 'Holiday']);

    bookingsAdmin($s['ops'], 'GET', "/bookings/{$b->id}")->assertOk()->assertJsonPath('data.conflict', 'The partner has blocked this date.');
});
