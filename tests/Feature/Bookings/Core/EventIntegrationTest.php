<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ReviewSource;
use App\Modules\Bookings\Models\Review;
use App\Modules\Customers\Domain\CustomerEvents;
use App\Modules\Events\Actions\Admin\CancelEvent;
use App\Modules\Events\Actions\Admin\CancelService;
use App\Modules\Events\Domain\EventStatus;
use App\Modules\Events\Domain\ServiceRequestStatus;
use App\Modules\Proposals\Actions\ReleaseAcceptedLines;
use App\Modules\Proposals\Models\AcceptedLine;
use App\Modules\Quotations\Support\OpenBookings;

// M3 spec § 3 last bullet and § 4.3 "Event workspace, customer detail and partner detail include bookings".

it('refuses to cancel an event with open bookings, without the refund sentence', function () {
    $s = bookingsAccepted();
    $ops = $s['ops'];

    bookingsAdmin($ops, 'POST', "/events/{$s['event']->id}/cancel", ['reason' => 'Customer changed plans'])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Cancel or complete the event’s bookings first (Bookings tab).']);
    expect(CancelEvent::OPEN_BOOKINGS)->not->toContain('Refunds');
});

it('cancels an event whose bookings are finished and keeps a completed booking line', function () {
    $s = bookingsAccepted(['catering', 'photography']);
    $done = bookingsAt($s['bookings']['catering'], BookingStatus::Completed);
    $gone = bookingsAt($s['bookings']['photography'], BookingStatus::Cancelled);

    bookingsAdmin($s['ops'], 'POST', "/events/{$s['event']->id}/cancel", ['reason' => 'Done'])->assertNoContent();

    expect(AcceptedLine::query()->findOrFail($done->accepted_line_id)->released_at)->toBeNull()
        ->and(AcceptedLine::query()->findOrFail($gone->accepted_line_id)->released_reason)->toBe(CancelEvent::RELEASED)
        ->and($s['event']->refresh()->status_internal)->toBe(EventStatus::Cancelled);
});

it('refuses to cancel a service with a live booking but allows it once the booking is cancelled', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Completed);
    $sr = $b->service_request_id;

    bookingsAdmin($s['ops'], 'POST', "/service-requests/{$sr}/cancel", ['reason' => 'No longer needed'])
        ->assertStatus(409)->assertJsonPath('message', CancelService::HAS_BOOKING);

    bookingsAt($b, BookingStatus::Cancelled);
    bookingsAdmin($s['ops'], 'POST', "/service-requests/{$sr}/cancel", ['reason' => 'No longer needed'])->assertNoContent();
    expect(AcceptedLine::query()->findOrFail($b->accepted_line_id)->released_at)->not->toBeNull();
});

it('closes an event only when every booking is finished', function () {
    $s = bookingsAccepted(['catering', 'photography']);
    bookingsAt($s['bookings']['catering'], BookingStatus::Completed);

    bookingsAdmin($s['ops'], 'POST', "/events/{$s['event']->id}/close")
        ->assertStatus(409)->assertJsonPath('message', '1 booking(s) are not completed yet.');

    bookingsAt($s['bookings']['photography'], BookingStatus::Cancelled);
    bookingsAdmin($s['ops'], 'POST', "/events/{$s['event']->id}/close")->assertNoContent();
    expect($s['event']->refresh()->status_internal)->toBe(EventStatus::Completed);
});

it('derives service and event statuses from booking statuses', function () {
    $s = bookingsAccepted(['catering', 'photography'], ['date' => eventsDate(60)]);
    $sr = fn (string $svc) => sourcingServiceRequest($s['event'], $svc)->refresh()->status_internal;

    bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    expect($sr('catering'))->toBe(ServiceRequestStatus::Booked)
        ->and($sr('photography'))->toBe(ServiceRequestStatus::AcceptedPendingConfirmation)
        ->and($s['event']->refresh()->status_internal)->toBe(EventStatus::BookingConfirmationPending);

    bookingsAt($s['bookings']['photography'], BookingStatus::Confirmed);
    expect($s['event']->refresh()->status_internal)->toBe(EventStatus::FullyBooked);

    bookingsAt($s['bookings']['catering'], BookingStatus::Completed);
    bookingsAt($s['bookings']['photography'], BookingStatus::Completed);
    expect($sr('catering'))->toBe(ServiceRequestStatus::Completed)
        ->and($s['event']->refresh()->status_internal)->toBe(EventStatus::Completed);
});

it('lists bookings and booking figures in the event workspace', function () {
    $s = bookingsAccepted(['catering', 'photography']);
    bookingsAt($s['bookings']['photography'], BookingStatus::Cancelled);

    $w = bookingsAdmin($s['ops'], 'GET', "/events/{$s['event']->id}")->assertOk()->json('data');
    expect($w['bookings'])->toHaveCount(2)
        ->and(collect($w['bookings'])->pluck('id')->all())->toContain($s['bookings']['catering']->id)
        ->and($w['financial'])->toBe(['bookedValue' => 10_584_000, 'partnerPayable' => 9_450_000, 'expectedRevenue' => 1_134_000, 'received' => 0, 'outstanding' => 0, 'refunds' => 0])
        ->and($w['payments'])->toBe([]);

    $execView = bookingsAdmin($s['executive'], 'GET', "/events/{$s['event']->id}")->assertOk()->json('data');
    expect($execView)->not->toHaveKey('financial')
        ->and($execView['bookings'][0])->not->toHaveKey('partnerPayable');
});

it('shows bookings and booked value on the customer', function () {
    $s = bookingsAccepted(['catering', 'photography']);
    bookingsAt($s['bookings']['photography'], BookingStatus::Cancelled);
    $other = customersMake(['name' => 'Zed Nobody']);

    $detail = bookingsAdmin($s['ops'], 'GET', "/customers/{$s['customer']->id}")->assertOk()->json('data');
    expect($detail['bookings'])->toHaveCount(2)
        ->and($detail['bookings'][0])->toHaveKeys(['reference', 'status', 'agreedAmount']);

    $rows = collect(bookingsAdmin($s['ops'], 'GET', '/customers?sort=bookedValue&dir=desc')->assertOk()->json('data'));
    expect($rows->first()['id'])->toBe($s['customer']->id)
        ->and($rows->first()['bookedValue'])->toBe(10_584_000)
        ->and($rows->firstWhere('id', $other->id)['bookedValue'] ?? 0)->toBe(0);
});

it('moves bookings, change requests and reviews when customers are merged', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Completed);
    $version = $b->version;
    $review = new Review;
    $review->forceFill(['booking_id' => $b->id, 'partner_id' => $b->partner_id, 'event_id' => $b->event_id, 'customer_id' => $b->customer_id, 'source' => ReviewSource::Staff, 'rating' => 4])->save();
    $target = customersMake(['name' => 'Target Customer']);

    $moved = app(CustomerEvents::class)->moveToCustomer($s['customer'], $target);

    expect($moved['bookings'])->toBe(1)
        ->and($b->refresh()->customer_id)->toBe($target->id)
        ->and($b->version)->toBe($version + 1)
        ->and($review->refresh()->customer_id)->toBe($target->id);
});

it('shows bookings, booking stats and reviews on the partner detail', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Completed);
    $review = new Review;
    $review->forceFill(['booking_id' => $b->id, 'partner_id' => $b->partner_id, 'event_id' => $b->event_id, 'customer_id' => $b->customer_id, 'source' => ReviewSource::Customer, 'rating' => 4, 'text' => 'Good'])->save();

    $d = bookingsAdmin($s['ops'], 'GET', "/partners/{$b->partner_id}")->assertOk()->json('data');
    expect($d['bookings'])->toHaveCount(1)
        ->and($d['bookings'][0]['id'])->toBe($b->id)
        ->and($d['stats'])->toMatchArray(['bookings' => 1, 'completed' => 1, 'cancelled' => 0, 'conversion' => 100])
        ->and($d['reviews'])->toHaveCount(1)
        ->and($d['reviews'][0])->toMatchArray(['rating' => 4, 'text' => 'Good', 'customerName' => $s['customer']->name]);
});

it('keeps a booked quotation locked until its booking is cancelled', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];

    expect(OpenBookings::exist($b->quotation_id))->toBeTrue();
    bookingsAt($b, BookingStatus::Completed);
    expect(OpenBookings::exist($b->quotation_id))->toBeTrue();
    bookingsAt($b, BookingStatus::Cancelled);
    ReleaseAcceptedLines::forBooking($b->id);
    expect(OpenBookings::exist($b->quotation_id))->toBeFalse();
});
