<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\App;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ReviewSource;
use App\Modules\Bookings\Integration\PartnerRatings;
use App\Modules\Bookings\Models\Review;
use App\Modules\Bookings\Support\BookingAccess;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Actions\App\AppDraftInput;
use App\Modules\Events\Support\Errors;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Models\CustomerAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `PUT /app/bookings/{id}/review` (M3 spec § 5, digest § 10.3; mobile mock
 * `submitReview`). Owner only. Creates the booking's review or updates it in
 * place; a review staff recorded is taken over by the customer (`source` →
 * `customer`, `recorded_by_id` cleared).
 *
 *   - booking not completed → 409 "You can review a booking once the service is completed.";
 *   - `rating` not a whole number 1–5 → 422 "Please give an overall rating.";
 *   - `text` > 2000 → 422 "Keep your review under 2000 characters.";
 *   - a sub-rating / `careRating` not null or 1–5 → 422 "Ratings must be between 1 and 5.";
 *   - `careComment` > 1000 → 422 "Keep your comment under 1000 characters.";
 *   - `photos` (attachment ids or `{id}` objects, ≤ 10) must be the
 *     account's own customer-visible uploads → 422 "One of the photos could not be found.".
 *
 * Effects: review saved `verified` (completed booking); partner rating
 * refreshed (`PartnerRatings::refresh`); task `feedback:{bookingId}`
 * completed; on create, customer-visible activity "Review submitted"
 * (`{rating}/5`); audit `review.created` / `review.updated`.
 */
final class SaveReview
{
    public const NOT_COMPLETED = 'You can review a booking once the service is completed.';

    public const RATING = 'Please give an overall rating.';

    public const TEXT_LONG = 'Keep your review under 2000 characters.';

    public const SUB_RATING = 'Ratings must be between 1 and 5.';

    public const CARE_LONG = 'Keep your comment under 1000 characters.';

    public const PHOTO_NOT_FOUND = 'One of the photos could not be found.';

    public const MAX_PHOTOS = 10;

    /** Purposes a review photo may have been uploaded with (no `review` purpose exists yet). */
    public const PHOTO_PURPOSES = [...AppDraftInput::EVENT_PURPOSES, 'message_attachment'];

    public const SUB_RATINGS = [
        'quality' => 'quality',
        'punctuality' => 'punctuality',
        'communication' => 'communication',
        'overallExperience' => 'overall_experience',
        'careRating' => 'care_rating',
    ];

    public function __invoke(Request $request, CustomerAccount $account, Customer $customer, string $bookingId): Review
    {
        $input = $this->validate($request, $account);

        return DB::transaction(function () use ($account, $customer, $bookingId, $input): Review {
            $booking = BookingAccess::forCustomer($customer, $bookingId, ownerOnly: true, lock: true);
            if ($booking->status !== BookingStatus::Completed) {
                throw Errors::conflict(self::NOT_COMPLETED);
            }

            $review = Review::query()->where('booking_id', $booking->id)->lockForUpdate()->first();
            $created = $review === null;
            $before = $created ? null : $this->audited($review);
            $review ??= new Review;
            $review->forceFill([
                ...$input,
                'booking_id' => $booking->id,
                'partner_id' => $booking->partner_id,
                'event_id' => $booking->event_id,
                'customer_id' => $booking->customer_id,
                'source' => ReviewSource::Customer,
                'verified' => true,
                'recorded_by_id' => null,
            ])->save();

            PartnerRatings::refresh($booking->partner_id);
            BookingEffects::completeTask("feedback:{$booking->id}", 'Customer reviewed the booking in the app');
            if ($created) {
                BookingEffects::activity($booking, 'Review submitted', "{$review->rating}/5", BookingActor::customer($customer), customerVisible: true);
            }
            Audit::record(
                $created ? 'review.created' : 'review.updated',
                $review,
                before: $before,
                after: $this->audited($review),
                actor: $account,
                entityLabel: $booking->reference,
            );

            return $review->refresh();
        });
    }

    /** @return array<string, mixed> column values */
    private function validate(Request $request, CustomerAccount $account): array
    {
        $rating = $request->input('rating');
        if (! is_int($rating) || $rating < 1 || $rating > 5) {
            throw Errors::app(['rating' => self::RATING]);
        }
        $text = $request->input('text');
        if ($text !== null && ! is_string($text)) {
            throw Errors::app(['text' => 'Send the review as text.']);
        }
        $text = trim((string) $text);
        if (mb_strlen($text) > 2000) {
            throw Errors::app(['text' => self::TEXT_LONG]);
        }

        $out = ['rating' => $rating, 'text' => $text];
        foreach (self::SUB_RATINGS as $key => $column) {
            $v = $request->input($key);
            if ($v !== null && (! is_int($v) || $v < 1 || $v > 5)) {
                throw Errors::app([$key => self::SUB_RATING]);
            }
            $out[$column] = $v;
        }

        $care = $request->input('careComment');
        if ($care !== null && ! is_string($care)) {
            throw Errors::app(['careComment' => 'Send the comment as text.']);
        }
        $care = is_string($care) ? trim($care) : '';
        if (mb_strlen($care) > 1000) {
            throw Errors::app(['careComment' => self::CARE_LONG]);
        }
        $out['care_comment'] = $care !== '' ? $care : null;
        $out['photo_attachment_ids'] = $this->photos($request->input('photos', $request->input('photoAttachmentIds')), $account);

        return $out;
    }

    /** @return list<string> */
    private function photos(mixed $raw, CustomerAccount $account): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw Errors::app(['photos' => 'Send the photos as a list.']);
        }
        if (count($raw) > self::MAX_PHOTOS) {
            throw Errors::app(['photos' => 'Add at most 10 photos.']);
        }
        $ids = [];
        foreach ($raw as $p) {
            $id = is_array($p) ? ($p['id'] ?? null) : $p;
            if (! is_string($id) || strlen($id) !== 26) {
                throw Errors::app(['photos' => self::PHOTO_NOT_FOUND]);
            }
            $ids[strtolower($id)] = true;
        }
        $ids = array_keys($ids);
        $found = Attachment::query()
            ->whereIn('id', $ids)
            ->where('owner_type', $account->getMorphClass())
            ->where('owner_id', $account->id)
            ->whereIn('purpose', self::PHOTO_PURPOSES)
            ->where('visibility', 'customer')
            ->count();
        if ($found !== count($ids)) {
            throw Errors::app(['photos' => self::PHOTO_NOT_FOUND]);
        }

        return $ids;
    }

    /** @return array<string, mixed> */
    private function audited(Review $r): array
    {
        return [
            'source' => $r->source->value,
            'rating' => $r->rating,
            'quality' => $r->quality,
            'punctuality' => $r->punctuality,
            'communication' => $r->communication,
            'overallExperience' => $r->overall_experience,
            'careRating' => $r->care_rating,
            'photoCount' => count($r->photo_attachment_ids),
        ];
    }
}
