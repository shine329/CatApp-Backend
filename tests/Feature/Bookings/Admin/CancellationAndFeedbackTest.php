<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Bookings\Actions\RequestCancellation;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ChangeRequestStatus;
use App\Modules\Bookings\Domain\ChangeRequestType;
use App\Modules\Bookings\Domain\ReviewSource;
use App\Modules\Bookings\Integration\PartnerRatings;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\BookingChangeRequest;
use App\Modules\Bookings\Models\Review;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Proposals\Models\AcceptedLine;
use Illuminate\Support\Facades\DB;

// M3 spec § 4.1: request / decide cancellation (no refunds), record feedback.

function bookingsAdminCustomerRequest(Booking $b, ChangeRequestType $type, string $message = 'We need to change plans'): BookingChangeRequest
{
    $c = new BookingChangeRequest;
    $c->forceFill(['booking_id' => $b->id, 'customer_id' => $b->customer_id, 'type' => $type, 'message' => $message])->save();

    return $c->refresh();
}

it('lets the executive request a cancellation', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Preparation);
    $manager = $s['ops'];

    bookingsAdmin($s['executive'], 'POST', "/bookings/{$b->id}/cancellation-request", ['by' => 'customer', 'reason' => 'Wedding postponed'], bookingsVersion($b))
        ->assertNoContent();

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::CancellationRequested)
        ->and($b->status_before_cancellation)->toBe(BookingStatus::Preparation)
        ->and($b->cancellation_reason)->toBe('customer: Wedding postponed')
        ->and(bookingsTask("cancellation:{$b->id}")->assignee_id)->toBe($manager->id)
        ->and(ActivityEntry::query()->where('title', "Cancellation requested for {$b->reference}")->value('internal'))->toBeFalse();
});

it('validates a cancellation request', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $post = fn (array $body, $user = null) => bookingsAdmin($user ?? $s['ops'], 'POST', "/bookings/{$b->id}/cancellation-request", $body, bookingsVersion($b));

    $post(['by' => 'someone', 'reason' => 'x'])->assertStatus(422)->assertJsonPath('message', 'Choose who asked for the cancellation.');
    $post(['by' => 'partner', 'reason' => '  '])->assertStatus(422)->assertJsonPath('message', 'A reason is required.');
    $post(['by' => 'partner', 'reason' => 'x'], staffUser(['partner_relations']))->assertForbidden();
    $b = bookingsAt($b, BookingStatus::InProgress);
    $post(['by' => 'catapp', 'reason' => 'x'])->assertStatus(409)
        ->assertJsonPath('message', 'This booking cannot move from "in progress" to "cancellation requested".');
});

it('declines a cancellation and restores the previous status', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Preparation);
    RequestCancellation::handle($b, 'partner', 'Short of staff', BookingActor::staff($s['ops']));

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/cancellation-decision", ['approve' => false, 'note' => 'Partner found extra staff'], bookingsVersion($b))
        ->assertNoContent();

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::Preparation)
        ->and($b->status_before_cancellation)->toBeNull()
        ->and($b->cancellation_reason)->toBeNull()
        ->and($b->revisions()->where('kind', 'status')->get()->last()->summary)->toBe('cancellation requested → preparation')
        ->and($b->revisions()->where('summary', 'cancellation requested → preparation')->value('reason'))->toBe('Cancellation declined: Partner found extra staff')
        ->and(AuditLog::query()->where('action', 'booking.cancellation_declined')->where('entity_id', $b->id)->exists())->toBeTrue()
        ->and(ActivityEntry::query()->where('title', "Cancellation request for {$b->reference} declined")->value('internal'))->toBeTrue()
        ->and(bookingsTask("cancellation:{$b->id}"))->toBeNull()
        ->and(bookingsOutbox(BookingEffects::CUSTOMER_BOOKING_CHANGED))->toBe([]);
});

it('tells the customer when their cancellation request is declined', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $request = bookingsAdminCustomerRequest($b, ChangeRequestType::Cancellation);
    RequestCancellation::handle($b, 'customer', 'We need to change plans', BookingActor::customer($s['customer']));

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/cancellation-decision", ['approve' => false, 'note' => 'The date is still possible'], bookingsVersion($b))
        ->assertNoContent();

    $request->refresh();
    expect($b->refresh()->status)->toBe(BookingStatus::Confirmed)
        ->and($request->status)->toBe(ChangeRequestStatus::Declined)
        ->and($request->response)->toBe('The date is still possible')
        ->and($request->decided_by_id)->toBe($s['ops']->id)
        ->and($request->decided_at)->not->toBeNull()
        ->and(ActivityEntry::query()->where('title', "Cancellation request for {$b->reference} declined")->value('internal'))->toBeFalse()
        ->and(bookingsOutbox(BookingEffects::CUSTOMER_BOOKING_CHANGED, 'customer'))->toHaveCount(1)
        ->and(AuditLog::query()->where('action', 'booking.change_request_decided')->where('entity_id', $request->id)->exists())->toBeTrue();
});

it('approves a cancellation and frees the service for sourcing', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $partnerUser = sourcingPartnerUser($s['partners']['catering']);
    $request = bookingsAdminCustomerRequest($b, ChangeRequestType::Cancellation);
    RequestCancellation::handle($b, 'customer', 'Event cancelled', BookingActor::customer($s['customer']));

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/cancellation-decision", ['approve' => true, 'note' => 'Within the free cancellation window'], bookingsVersion($b))
        ->assertNoContent();

    $b->refresh();
    expect($b->status)->toBe(BookingStatus::Cancelled)
        ->and($b->cancelled_at)->not->toBeNull()
        ->and($b->revisions()->where('summary', 'cancellation requested → cancelled')->value('reason'))->toBe('Cancellation approved: Within the free cancellation window');
    $line = AcceptedLine::query()->findOrFail($b->accepted_line_id);
    expect($line->released_at)->not->toBeNull()
        ->and($line->released_reason)->toBe('booking_cancelled')
        ->and(bookingsTask("confirm-booking:{$b->id}"))->toBeNull()
        ->and(DB::table('tasks')->where('auto_key', "confirm-booking:{$b->id}")->value('status'))->toBe('cancelled')
        ->and(DB::table('tasks')->where('auto_key', "cancellation:{$b->id}")->value('status'))->toBe('done');
    expect($request->refresh()->status)->toBe(ChangeRequestStatus::Approved)
        ->and($request->response)->toBe('Within the free cancellation window')
        ->and(AuditLog::query()->where('action', 'booking.cancellation_approved')->where('entity_id', $b->id)->exists())->toBeTrue()
        ->and(ActivityEntry::query()->where('title', "{$b->reference} cancelled")->value('internal'))->toBeFalse()
        ->and(collect(bookingsOutbox('booking_confirmed', 'user'))->firstWhere('recipient_id', $partnerUser->id)->title)->toBe("Booking cancelled: {$b->reference}")
        ->and(bookingsOutbox(BookingEffects::CUSTOMER_BOOKING_CHANGED, 'customer'))->toHaveCount(1);
    // No money records exist in M3.
    expect(DB::getSchemaBuilder()->hasTable('refunds'))->toBeFalse();
});

it('declines an open customer modification request when the booking is cancelled', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $request = bookingsAdminCustomerRequest($b, ChangeRequestType::Modification, 'Please add desserts');
    RequestCancellation::handle($b, 'catapp', 'Venue closed', BookingActor::staff($s['ops']));

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/cancellation-decision", ['approve' => true, 'note' => 'Venue closed by the authorities'], bookingsVersion($b))
        ->assertNoContent();
    expect($request->refresh()->status)->toBe(ChangeRequestStatus::Declined)
        ->and($request->response)->toBe('Venue closed by the authorities');
});

it('validates a cancellation decision', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $post = fn (array $body, $user = null) => bookingsAdmin($user ?? $s['ops'], 'POST', "/bookings/{$b->id}/cancellation-decision", $body, bookingsVersion($b));

    $post(['approve' => true, 'note' => 'x'])->assertStatus(409)->assertJsonPath('message', 'There is no cancellation request.');
    $b = bookingsAt($b, BookingStatus::CancellationRequested);
    $post(['approve' => 'yes', 'note' => 'x'])->assertStatus(422)->assertJsonPath('message', 'Choose whether to approve the cancellation.');
    $post(['approve' => true, 'note' => ' '])->assertStatus(422)->assertJsonPath('message', 'Record the decision note.');
    $post(['approve' => true, 'note' => 'x'], $s['executive'])->assertForbidden();
    expect($b->refresh()->status)->toBe(BookingStatus::CancellationRequested);
});

it('records staff feedback on a completed booking', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Completed);
    BookingEffects::openTask($b, "feedback:{$b->id}", 'Collect feedback', null, null);
    $before = $b->version;

    bookingsAdmin($s['executive'], 'POST', "/bookings/{$b->id}/review", ['rating' => 4, 'text' => ' Lovely food '], bookingsVersion($b))->assertNoContent();

    $review = Review::query()->where('booking_id', $b->id)->sole();
    expect($review->source)->toBe(ReviewSource::Staff)
        ->and($review->rating)->toBe(4)
        ->and($review->text)->toBe('Lovely food')
        ->and($review->verified)->toBeTrue()
        ->and($review->recorded_by_id)->toBe($s['executive']->id)
        ->and($review->partner_id)->toBe($b->partner_id)
        ->and($review->customer_id)->toBe($b->customer_id)
        ->and(PartnerRatings::for($b->partner_id))->toBe(['rating' => 4.0, 'reviewCount' => 1])
        ->and(bookingsTask("feedback:{$b->id}"))->toBeNull()
        ->and(ActivityEntry::query()->where('title', 'Customer feedback recorded (4/5)')->value('internal'))->toBeFalse()
        ->and(AuditLog::query()->where('action', 'booking.feedback_recorded')->where('entity_id', $review->id)->exists())->toBeTrue()
        ->and($b->refresh()->version)->toBe($before + 1);

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/review", ['rating' => 5], bookingsVersion($b))
        ->assertStatus(409)->assertJsonPath('message', 'Feedback was already recorded for this booking.');
});

it('validates staff feedback', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $post = fn (array $body, $user = null) => bookingsAdmin($user ?? $s['ops'], 'POST', "/bookings/{$b->id}/review", $body, bookingsVersion($b));

    $post(['rating' => 5])->assertStatus(409)->assertJsonPath('message', 'Feedback can be recorded only for completed bookings.');
    $b = bookingsAt($b, BookingStatus::Completed);
    $post(['rating' => 0])->assertStatus(422)->assertJsonPath('message', 'Rating must be 1–5.');
    $post(['rating' => '5'])->assertStatus(422)->assertJsonPath('message', 'Rating must be 1–5.');
    $post(['rating' => 5, 'text' => str_repeat('x', 2001)])->assertStatus(422)->assertJsonValidationErrors('text');
    // bookings.confirm alone does not record feedback; neither does partner relations.
    $post(['rating' => 5], staffUser(['partner_relations']))->assertForbidden();
    expect(Review::query()->count())->toBe(0);
});
