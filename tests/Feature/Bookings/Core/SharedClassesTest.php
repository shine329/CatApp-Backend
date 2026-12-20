<?php

declare(strict_types=1);

use App\Modules\Bookings\Actions\RequestCancellation;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ReviewSource;
use App\Modules\Bookings\Integration\PartnerBookings;
use App\Modules\Bookings\Integration\PartnerRatings;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\Review;
use App\Modules\Bookings\Support\BookingAccess;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Bookings\Support\CapacityConflict;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Partners\Domain\AvailabilityKind;
use App\Modules\Partners\Models\PartnerAvailability;
use App\Modules\Sourcing\Queries\EligiblePartners;
use App\Modules\Sourcing\Support\PartnerStats;
use App\Shared\StateMachine\TransitionError;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

// The frozen classes other M3 packages call.

it('requests a cancellation and remembers the status to restore', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Preparation);
    $manager = bookingsOps('Aaron Manager');

    RequestCancellation::handle($b, 'customer', '  Wedding postponed  ', BookingActor::staff($s['executive']));

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::CancellationRequested)
        ->and($b->status_before_cancellation)->toBe(BookingStatus::Preparation)
        ->and($b->cancellation_reason)->toBe('customer: Wedding postponed')
        ->and($b->revisions()->where('kind', 'status')->sole()->reason)->toBe('customer request: Wedding postponed');
    $task = bookingsTask("cancellation:{$b->id}");
    expect($task->title)->toBe("Decide cancellation request {$b->reference}")
        ->and($task->priority)->toBe('high')
        ->and($task->assignee_id)->toBe($manager->id)
        ->and(ActivityEntry::query()->where('title', "Cancellation requested for {$b->reference}")->value('internal'))->toBeFalse();
});

it('allows a cancellation request from disputed and refuses it where the machine does', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Disputed);
    RequestCancellation::handle($b, 'catapp', 'Cannot resolve', BookingActor::system());
    expect($b->refresh()->status)->toBe(BookingStatus::CancellationRequested)
        ->and($b->status_before_cancellation)->toBe(BookingStatus::Disputed);

    $done = bookingsAt($b, BookingStatus::InProgress);
    expect(fn () => RequestCancellation::handle($done, 'partner', 'Sick', BookingActor::system()))
        ->toThrow(TransitionError::class, 'This booking cannot move from "in progress" to "cancellation requested".');
    expect(fn () => RequestCancellation::handle($done, 'someone', 'x', BookingActor::system()))->toThrow(HttpResponseException::class);
    try {
        RequestCancellation::handle($done, 'catapp', '   ', BookingActor::system());
    } catch (HttpResponseException $e) {
        expect($e->getResponse()->getStatusCode())->toBe(422)
            ->and(json_decode((string) $e->getResponse()->getContent(), true)['message'])->toBe('A reason is required.');
    }
});

it('finds bookings for staff, partner and customer, 404 otherwise', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $partnerUser = sourcingPartnerUser($s['partners']['catering']);
    $stranger = sourcingPartnerUser(sourcingPartner('catering'));

    expect(BookingAccess::forStaff($s['ops'], strtoupper($b->id))->id)->toBe($b->id)
        ->and(BookingAccess::forPartner($partnerUser, $b->id)->id)->toBe($b->id)
        ->and(BookingAccess::forCustomer($s['customer'], $b->id, true)->id)->toBe($b->id);
    foreach ([
        fn () => BookingAccess::forStaff(sourcingExecutive('Other'), $b->id),
        fn () => BookingAccess::forStaff($partnerUser, $b->id),
        fn () => BookingAccess::forPartner($stranger, $b->id),
        fn () => BookingAccess::forCustomer(customersMake(), $b->id, false),
        fn () => BookingAccess::forStaff($s['ops'], 'short'),
    ] as $call) {
        expect($call)->toThrow(HttpException::class, 'Booking not found.');
    }
});

it('reports capacity conflicts and counts partner bookings', function () {
    $date = eventsDate(45);
    $s = bookingsAccepted(['catering'], ['date' => $date]);
    $b = $s['bookings']['catering'];
    $partner = $s['partners']['catering'];
    $partner->forceFill(['daily_capacity' => 1])->save();

    expect(CapacityConflict::for($b))->toBeNull()
        ->and(PartnerBookings::countOnDate($partner->id, $date))->toBe(1)
        ->and(PartnerBookings::inRange($partner->id, eventsDate(44), eventsDate(46))->pluck('id')->all())->toBe([$b->id])
        ->and(PartnerBookings::inRange($partner->id, eventsDate(46), eventsDate(50)))->toHaveCount(0)
        ->and(PartnerBookings::capacityOnDate([$partner->id], $date))->toBe([$partner->id => 1])
        ->and(CapacityConflict::check($partner->id, $date))->toBe('The partner already has 1 booking(s) on this date (capacity 1).')
        ->and(CapacityConflict::check($partner->id, null))->toBeNull();

    $mark = PartnerAvailability::query()->create(['partner_id' => $partner->id, 'date' => $date, 'kind' => AvailabilityKind::Capacity, 'capacity' => 3]);
    expect(CapacityConflict::check($partner->id, $date))->toBeNull();
    $mark->forceFill(['kind' => AvailabilityKind::Blocked, 'capacity' => null])->save();
    expect(CapacityConflict::for($b))->toBe(CapacityConflict::BLOCKED);

    // Finished bookings free the date.
    bookingsAt($b, BookingStatus::Completed);
    expect(PartnerBookings::countOnDate($partner->id, $date))->toBe(0)
        ->and(PartnerBookings::capacityOnDate([$partner->id], $date))->toBe([]);
});

it('counts bookings holding the date in partner eligibility', function () {
    $date = eventsDate(45);
    $s = bookingsAccepted(['catering'], ['date' => $date]);
    $partner = $s['partners']['catering'];
    $partner->forceFill(['daily_capacity' => 1])->save();
    $next = sourcingVerifiedEvent(['catering'], ['date' => $date]);

    $rows = app(EligiblePartners::class)(sourcingServiceRequest($next, 'catering')->id, $s['ops']);
    $row = collect($rows)->firstWhere('partnerId', $partner->id);
    expect($row['bookingsOnDate'])->toBe(1)
        ->and($row['eligible'])->toBeFalse()
        ->and($row['reasons'])->toContain('Fully booked (1/1)');
});

it('rates partners from verified reviews, else from the partner record', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Completed);
    $pid = $b->partner_id;
    DB::table('service_partners')->where('id', $pid)->update(['rating_avg' => '3.9', 'rating_count' => 7]);

    expect(PartnerRatings::for($pid))->toBe(['rating' => 3.9, 'reviewCount' => 7]);

    $review = new Review;
    $review->forceFill(['booking_id' => $b->id, 'partner_id' => $pid, 'event_id' => $b->event_id, 'customer_id' => $b->customer_id, 'source' => ReviewSource::Customer, 'rating' => 4])->save();
    expect(PartnerRatings::for($pid))->toBe(['rating' => 4.0, 'reviewCount' => 1]);

    PartnerRatings::refresh($pid);
    expect(DB::table('service_partners')->where('id', $pid)->value('rating_avg'))->toBe('4.0')
        ->and(PartnerStats::for($pid))->toMatchArray(['rating' => 4.0, 'reviewCount' => 1, 'completed' => 1, 'bookings' => 1, 'active' => 0]);
});

it('rounds the review mean half up to one decimal', function () {
    $s = bookingsAccepted(['catering', 'photography', 'decoration']);
    $pid = $s['bookings']['catering']->partner_id;
    // Point the three bookings at one partner to average three reviews: 5, 4, 4 → 4.333 → 4.3; 5, 5, 4 → 4.67 → 4.7; 5, 4 → 4.5.
    $ratings = [5, 5, 4];
    foreach (array_values($s['bookings']) as $i => $booking) {
        $r = new Review;
        $r->forceFill(['booking_id' => $booking->id, 'partner_id' => $pid, 'event_id' => $booking->event_id, 'customer_id' => $booking->customer_id, 'source' => ReviewSource::Customer, 'rating' => $ratings[$i]])->save();
    }
    expect(PartnerRatings::for($pid)['rating'])->toBe(4.7)
        ->and(PartnerRatings::for($pid)['reviewCount'])->toBe(3);
});

it('writes customer outbox rows, tasks and notifications through the effects helper', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $partnerUser = sourcingPartnerUser($s['partners']['catering']);

    BookingEffects::customerOutbox($b, BookingEffects::CUSTOMER_BOOKING_CONFIRMED);
    BookingEffects::customerOutbox($b, BookingEffects::CUSTOMER_BOOKING_CHANGED, ['change' => 'reschedule']);
    BookingEffects::customerOutbox($b, BookingEffects::CUSTOMER_BOOKING_CHANGED, ['title' => 'Custom', 'body' => 'Body']);
    $confirmed = bookingsOutbox('bookingConfirmed', 'customer');
    $changed = bookingsOutbox('bookingChanged', 'customer');
    expect($confirmed)->toHaveCount(1)
        ->and($confirmed[0]->recipient_id)->toBe($b->customer_id)
        ->and($confirmed[0]->title)->toBe("Booking {$b->reference} confirmed")
        ->and($confirmed[0]->link)->toBe("/bookings/{$b->id}")
        ->and(json_decode((string) $confirmed[0]->payload, true))->toMatchArray(['bookingId' => $b->id, 'eventId' => $b->event_id, 'reference' => $b->reference])
        ->and($changed)->toHaveCount(2)
        ->and(json_decode((string) $changed[0]->payload, true)['change'])->toBe('reschedule')
        ->and($changed[1]->title)->toBe('Custom');

    BookingEffects::notifyPartnerUsers($b, "Please confirm booking {$b->reference}", 'Catering on date', "confirm-request:{$b->id}", $s['ops']);
    BookingEffects::notifyExecutive($b, 'Hello', 'Body', "x:{$b->id}", null, BookingEffects::PARTNER_RESPONSE);
    expect(collect(bookingsOutbox('booking_confirmed', 'user'))->pluck('recipient_id')->all())->toBe([$partnerUser->id])
        ->and(bookingsOutbox('booking_confirmed', 'user')[0]->link)->toBe("/partner/bookings/{$b->id}")
        ->and(bookingsOutbox('partner_response', 'user')[0]->recipient_id)->toBe($s['executive']->id);

    BookingEffects::openTask($b, "feedback:{$b->id}", "Collect customer feedback for {$b->reference}", null, BookingEffects::executiveId($b), Priority::Normal, 48);
    expect(bookingsTask("feedback:{$b->id}")->related_id)->toBe($b->id);
    expect(BookingEffects::retitleTask("feedback:{$b->id}", 'New title', 8, Priority::High))->toBeTrue()
        ->and(bookingsTask("feedback:{$b->id}")->title)->toBe('New title');
    BookingEffects::completeTask("feedback:{$b->id}", 'Done');
    expect(bookingsTask("feedback:{$b->id}"))->toBeNull()
        ->and(BookingEffects::retitleTask("feedback:{$b->id}", 'x'))->toBeFalse();
});

it('keeps booking history append-only', function () {
    $b = bookingsAccepted()['bookings']['catering'];
    $rev = $b->revisions()->sole();

    expect(fn () => $rev->forceFill(['summary' => 'changed'])->save())->toThrow(LogicException::class);
    expect(fn () => DB::transaction(fn () => DB::table('booking_revisions')->where('id', $rev->id)->update(['summary' => 'x'])))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('bookings')->where('id', $b->id)->update(['margin' => 1])))
        ->toThrow(QueryException::class);
    expect(Booking::query()->find($b->id)?->margin)->toBe(1_134_000);
});
