<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ReviewSource;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\Review;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Models\CustomerAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

// M3 spec § 5: customer reviews (digest § 2.7, § 10.3).

/** @return array{0: array<string, mixed>, 1: Booking} a completed app booking */
function bookingsCCompleted(): array
{
    $s = bookingsAccepted(['catering'], ['app' => true]);

    return [$s, bookingsAt($s['bookings']['catering'], BookingStatus::Completed)];
}

function bookingsCReview(string $token, Booking $b, array $body): TestResponse
{
    return eventsApp($token, 'PUT', "/bookings/{$b->id}/review", $body);
}

function bookingsCPhoto(string $accountId, string $purpose = 'event_inspiration', string $visibility = 'customer'): Attachment
{
    return Attachment::query()->create([
        'owner_type' => (new CustomerAccount)->getMorphClass(),
        'owner_id' => $accountId,
        'uploaded_by_label' => 'Asha',
        'purpose' => $purpose,
        'visibility' => $visibility,
        'disk' => 's3_private',
        'path' => 'uploads/'.Str::ulid().'/food.jpg',
        'original_name' => 'food.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 2048,
        'sha256' => str_repeat('b', 64),
    ]);
}

it('returns null before a review exists', function () {
    [$s, $b] = bookingsCCompleted();

    eventsApp($s['token'], 'GET', "/bookings/{$b->id}/review")->assertOk()->assertExactJson(['data' => null]);
});

it('creates the customer review, refreshes the partner rating and completes the feedback task', function () {
    [$s, $b] = bookingsCCompleted();
    $account = CustomerAccount::query()->where('id', $s['customer']->account_id)->firstOrFail();
    $photo = bookingsCPhoto($account->id);
    BookingEffects::openTask($b, "feedback:{$b->id}", "Collect customer feedback for {$b->reference}", null, null, Priority::Normal, 48);

    $data = bookingsCReview($s['token'], $b, [
        'rating' => 4, 'text' => '  Lovely food.  ', 'quality' => 5, 'punctuality' => 3, 'communication' => 4,
        'overallExperience' => 4, 'photos' => [['id' => $photo->id]], 'careRating' => 5, 'careComment' => 'Helpful team',
    ])->assertOk()->json('data');

    $review = Review::query()->where('booking_id', $b->id)->sole();
    expect(array_keys($data))->toBe(['id', 'bookingId', 'eventId', 'rating', 'text', 'quality', 'punctuality', 'communication', 'overallExperience', 'photos', 'careRating', 'careComment', 'source', 'createdAt', 'updatedAt'])
        ->and($data)->toMatchArray([
            'id' => $review->id, 'bookingId' => $b->id, 'eventId' => $b->event_id, 'rating' => 4, 'text' => 'Lovely food.',
            'quality' => 5, 'punctuality' => 3, 'communication' => 4, 'overallExperience' => 4,
            'careRating' => 5, 'careComment' => 'Helpful team', 'source' => 'customer',
        ])
        ->and($data['photos'][0]['id'])->toBe($photo->id)
        ->and($data['photos'][0]['url'])->toBe("/api/v1/app/files/{$photo->id}")
        ->and($review->verified)->toBeTrue()
        ->and($review->source)->toBe(ReviewSource::Customer)
        ->and($review->partner_id)->toBe($b->partner_id)
        ->and($review->customer_id)->toBe($b->customer_id);

    $partner = DB::table('service_partners')->where('id', $b->partner_id)->first();
    expect((float) $partner->rating_avg)->toBe(4.0)->and($partner->rating_count)->toBe(1)
        ->and(bookingsTask("feedback:{$b->id}"))->toBeNull()
        ->and(ActivityEntry::query()->where('title', 'Review submitted')->where('detail', '4/5')->where('internal', false)->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'review.created')->sole()->actor_type)->toBe('customer');

    eventsApp($s['token'], 'GET', "/bookings/{$b->id}/review")->assertOk()->assertJsonPath('data', $data);
    eventsApp($s['token'], 'GET', "/bookings/{$b->id}")->assertOk()->assertJsonPath('data.reviewId', $review->id)
        ->assertJsonPath('data.partner.rating', 4)->assertJsonPath('data.partner.reviewCount', 1);
});

it('updates the review in place', function () {
    [$s, $b] = bookingsCCompleted();
    $first = bookingsCReview($s['token'], $b, ['rating' => 2, 'text' => 'Late'])->assertOk()->json('data');

    $second = bookingsCReview($s['token'], $b, ['rating' => 5, 'text' => 'Sorted out, great in the end'])->assertOk()->json('data');
    expect($second['id'])->toBe($first['id'])
        ->and($second['rating'])->toBe(5)
        ->and($second['quality'])->toBeNull()
        ->and(Review::query()->count())->toBe(1)
        ->and(ActivityEntry::query()->where('title', 'Review submitted')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'review.updated')->sole()->before['rating'])->toBe(2)
        ->and((float) DB::table('service_partners')->where('id', $b->partner_id)->value('rating_avg'))->toBe(5.0);
});

it('takes over feedback staff recorded for the booking', function () {
    [$s, $b] = bookingsCCompleted();
    $staff = new Review;
    $staff->forceFill([
        'booking_id' => $b->id, 'partner_id' => $b->partner_id, 'event_id' => $b->event_id, 'customer_id' => $b->customer_id,
        'source' => ReviewSource::Staff, 'rating' => 3, 'text' => 'Told us by phone', 'verified' => true, 'recorded_by_id' => $s['executive']->id,
    ])->save();

    eventsApp($s['token'], 'GET', "/bookings/{$b->id}/review")->assertOk()->assertJsonPath('data.source', 'staff');
    bookingsCReview($s['token'], $b, ['rating' => 4, 'text' => 'My own words'])->assertOk()
        ->assertJsonPath('data.id', $staff->id)->assertJsonPath('data.source', 'customer');
    $staff->refresh();
    expect($staff->source)->toBe(ReviewSource::Customer)->and($staff->recorded_by_id)->toBeNull()->and($staff->text)->toBe('My own words');
});

it('refuses reviews before the service is completed', function (BookingStatus $status) {
    $s = bookingsAccepted(['catering'], ['app' => true]);
    $b = bookingsAt($s['bookings']['catering'], $status);

    bookingsCReview($s['token'], $b, ['rating' => 5])->assertStatus(409)
        ->assertJsonPath('message', 'You can review a booking once the service is completed.');
    expect(Review::query()->count())->toBe(0);
})->with([BookingStatus::ConfirmationPending, BookingStatus::Confirmed, BookingStatus::InProgress, BookingStatus::Cancelled]);

it('validates the review', function (array $body, string $field, string $message) {
    [$s, $b] = bookingsCCompleted();

    bookingsCReview($s['token'], $b, $body)->assertStatus(422)
        ->assertJsonPath('message', $message)->assertJsonPath("errors.{$field}.0", $message);
})->with([
    'no rating' => [['text' => 'Nice'], 'rating', 'Please give an overall rating.'],
    'rating 0' => [['rating' => 0], 'rating', 'Please give an overall rating.'],
    'rating 6' => [['rating' => 6], 'rating', 'Please give an overall rating.'],
    'rating text' => [['rating' => '5'], 'rating', 'Please give an overall rating.'],
    'long text' => [['rating' => 5, 'text' => str_repeat('a', 2001)], 'text', 'Keep your review under 2000 characters.'],
    'sub rating' => [['rating' => 5, 'punctuality' => 9], 'punctuality', 'Ratings must be between 1 and 5.'],
    'care rating' => [['rating' => 5, 'careRating' => 0], 'careRating', 'Ratings must be between 1 and 5.'],
    'care comment' => [['rating' => 5, 'careComment' => str_repeat('a', 1001)], 'careComment', 'Keep your comment under 1000 characters.'],
    'unknown photo' => [['rating' => 5, 'photos' => ['01jzzzzzzzzzzzzzzzzzzzzzzz']], 'photos', 'One of the photos could not be found.'],
]);

it('accepts only the customer\'s own customer-visible uploads as photos', function () {
    [$s, $b] = bookingsCCompleted();
    $account = $s['customer']->account_id;
    $other = customerSignIn('9876500125');

    foreach ([bookingsCPhoto($other['customer']['id']), bookingsCPhoto($account, 'payment_proof'), bookingsCPhoto($account, 'event_inspiration', 'internal')] as $photo) {
        bookingsCReview($s['token'], $b, ['rating' => 5, 'photos' => [$photo->id]])->assertStatus(422)
            ->assertJsonPath('message', 'One of the photos could not be found.');
    }
    bookingsCReview($s['token'], $b, ['rating' => 5, 'photos' => array_fill(0, 11, bookingsCPhoto($account)->id)])->assertStatus(422)
        ->assertJsonPath('message', 'Add at most 10 photos.');
});

it('keeps reviews owner-only', function () {
    [$s, $b] = bookingsCCompleted();
    $stranger = customerSignIn('9876500126')['token'];

    eventsApp($stranger, 'GET', "/bookings/{$b->id}/review")->assertNotFound()->assertJsonPath('message', 'Booking not found.');
    bookingsCReview($stranger, $b, ['rating' => 5])->assertNotFound()->assertJsonPath('message', 'Booking not found.');
});
