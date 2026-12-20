<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ReviewSource;
use App\Modules\Bookings\Integration\PartnerRatings;
use App\Modules\Bookings\Models\Review;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/bookings/{id}/review {rating, text?}` (console `recordReview`,
 * bk:396–408; M3 spec § 4.1). Executive or `bookings.manage`.
 *
 *   - not completed → 409 "Feedback can be recorded only for completed bookings.";
 *   - rating not an integer 1–5 → 422 "Rating must be 1–5.";
 *   - text over 2000 characters → 422;
 *   - any review exists (customer or staff) → 409 "Feedback was already recorded for this booking.".
 *
 * Writes a `staff` review (`verified`, `recorded_by_id`), refreshes the
 * partner rating, completes `feedback:{id}`, customer-visible activity
 * "Customer feedback recorded ({rating}/5)", audit `booking.feedback_recorded`.
 * The booking's version moves (the review is part of the booking detail).
 */
final class RecordFeedback
{
    public const NOT_COMPLETED = 'Feedback can be recorded only for completed bookings.';

    public const RATING_INVALID = 'Rating must be 1–5.';

    public const EXISTS = 'Feedback was already recorded for this booking.';

    public function __invoke(Request $request, string $id, User $actor): void
    {
        DB::transaction(function () use ($request, $id, $actor): void {
            $booking = StaffBookingWrite::open($request, $id, $actor, ['bookings.manage'], executiveAllowed: true);
            if ($booking->status !== BookingStatus::Completed) {
                throw Errors::conflict(self::NOT_COMPLETED);
            }
            $rating = $request->input('rating');
            if (! is_int($rating) || $rating < 1 || $rating > 5) {
                throw Errors::invalid(['rating' => [self::RATING_INVALID]], self::RATING_INVALID);
            }
            $text = StaffBookingWrite::optionalText($request->input('text'), 'text', 2000) ?? '';
            if (Review::query()->where('booking_id', $booking->id)->exists()) {
                throw Errors::conflict(self::EXISTS);
            }

            $review = new Review;
            $review->forceFill([
                'booking_id' => $booking->id,
                'partner_id' => $booking->partner_id,
                'event_id' => $booking->event_id,
                'customer_id' => $booking->customer_id,
                'source' => ReviewSource::Staff,
                'rating' => $rating,
                'text' => $text,
                'verified' => true,
                'recorded_by_id' => $actor->id,
            ])->save();
            BookingLifecycle::bumpVersion($booking);
            PartnerRatings::refresh($booking->partner_id);

            BookingEffects::completeTask("feedback:{$booking->id}", 'Feedback recorded');
            BookingEffects::activity($booking, "Customer feedback recorded ({$rating}/5)", null, BookingActor::staff($actor), customerVisible: true);
            Audit::record('booking.feedback_recorded', $review, after: ['rating' => $rating, 'source' => ReviewSource::Staff->value], actor: $actor, entityLabel: $booking->reference);
        });
    }
}
