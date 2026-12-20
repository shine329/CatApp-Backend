<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ReviewSource;
use App\Modules\Bookings\Models\Review;
use App\Modules\Events\Http\App\AppEventPresenter;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\Event;
use Illuminate\Support\Facades\DB;

// M3: the app event shapes know about bookings; event cancellation requests while bookings are active (digest § 10.3).

it('links each service request to its live booking', function () {
    $s = bookingsAccepted(['catering', 'photography'], ['app' => true]);
    $catering = $s['bookings']['catering'];
    $photo = $s['bookings']['photography'];
    bookingsAt($photo, BookingStatus::Confirmed);

    $srs = collect(eventsApp($s['token'], 'GET', "/events/{$s['event']->id}/service-requests")->assertOk()->json('data'))->keyBy('serviceCategoryId');
    expect($srs['catering']['bookingId'])->toBe($catering->id)
        ->and($srs['catering']['statusMessage'])->toStartWith('Accepted in ')->toEndWith(' – awaiting confirmation.')
        ->and($srs['photography']['bookingId'])->toBe($photo->id)
        ->and($srs['photography']['statusMessage'])->toBe("Booked with {$s['partners']['photography']->business_name}.");

    bookingsAt($catering, BookingStatus::Cancelled);
    $srs = collect(eventsApp($s['token'], 'GET', "/events/{$s['event']->id}/service-requests")->assertOk()->json('data'))->keyBy('serviceCategoryId');
    expect($srs['catering']['bookingId'])->toBeNull();
});

it('asks the customer to rate completed bookings once, until reviewed', function () {
    $s = bookingsAccepted(['catering', 'photography'], ['app' => true]);
    $pending = fn (): array => collect(eventsApp($s['token'], 'GET', '/events')->assertOk()->json('data'))
        ->firstWhere('event.id', $s['event']->id)['pendingActions'];

    expect($pending())->not->toContain('Rate your experience');
    $a = bookingsAt($s['bookings']['catering'], BookingStatus::Completed);
    $b = bookingsAt($s['bookings']['photography'], BookingStatus::Completed);
    expect(array_count_values($pending())['Rate your experience'] ?? 0)->toBe(1);

    foreach ([$a, $b] as $booking) {
        $r = new Review;
        $r->forceFill(['booking_id' => $booking->id, 'partner_id' => $booking->partner_id, 'event_id' => $booking->event_id, 'customer_id' => $booking->customer_id, 'source' => ReviewSource::Customer, 'rating' => 5])->save();
    }
    expect($pending())->not->toContain('Rate your experience')
        ->and(array_filter($pending(), fn (string $p): bool => str_contains(strtolower($p), 'payment')))->toBe([]);
});

it('records an event cancellation request without touching active bookings', function () {
    $s = bookingsAccepted(['catering'], ['app' => true]);
    $event = $s['event'];
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $manager = staffUser(['operations_manager']);

    eventsApp($s['token'], 'POST', "/events/{$event->id}/cancellation-request", ['reason' => 'Family emergency'])->assertNoContent();

    $fresh = Event::query()->findOrFail($event->id);
    expect($fresh->cancelled_at)->toBeNull()
        ->and($b->refresh()->status)->toBe(BookingStatus::Confirmed);
    $task = bookingsTask("event-cancellation:{$event->id}");
    expect($task)->not->toBeNull()
        ->and($task->title)->toBe("Customer asked to cancel {$fresh->label()}")
        ->and($task->description)->toBe('Family emergency')
        ->and($task->priority)->toBe('high')
        ->and($task->assignee_id)->toBe($s['executive']->id);
    expect(ActivityEntry::query()->where('event_id', $event->id)->where('title', 'Event cancellation requested')->where('internal', false)->sole()->detail)->toBe('Family emergency')
        ->and(AuditLog::query()->where('action', 'event.cancellation_requested')->sole()->actor_type)->toBe('customer');
    $recipients = collect(eventsOutbox('event_cancellation_requested'))->pluck('recipient_id')->all();
    expect($recipients)->toContain($s['executive']->id)->toContain($manager->id);

    eventsApp($s['token'], 'GET', "/events/{$event->id}")->assertOk()
        ->assertJsonPath('data.statusMessage', AppEventPresenter::CANCELLATION_REQUESTED);

    // Asking again while staff review it changes nothing.
    eventsApp($s['token'], 'POST', "/events/{$event->id}/cancellation-request", ['reason' => 'Still cancelling'])->assertNoContent();
    expect(ActivityEntry::query()->where('title', 'Event cancellation requested')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'event.cancellation_requested')->count())->toBe(1);

    // Once staff close the task (e.g. after cancelling the bookings), the message goes.
    DB::table('tasks')->where('auto_key', "event-cancellation:{$event->id}")->update(['status' => 'done']);
    eventsApp($s['token'], 'GET', "/events/{$event->id}")->assertOk()
        ->assertJsonPath('data.statusMessage', null);
});

it('still cancels the event at once when every booking is cancelled or completed', function () {
    $s = bookingsAccepted(['catering', 'photography'], ['app' => true]);
    bookingsAt($s['bookings']['catering'], BookingStatus::Cancelled);
    bookingsAt($s['bookings']['photography'], BookingStatus::Completed);

    eventsApp($s['token'], 'POST', "/events/{$s['event']->id}/cancellation-request", ['reason' => 'Plans changed'])->assertNoContent();
    expect(Event::query()->findOrFail($s['event']->id)->cancelled_at)->not->toBeNull()
        ->and(bookingsTask("event-cancellation:{$s['event']->id}"))->toBeNull();
});
