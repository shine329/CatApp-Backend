<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Http\App;

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ChangeRequestType;
use App\Modules\Bookings\Integration\PartnerRatings;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\BookingChangeRequest;
use App\Modules\Bookings\Models\Review;
use App\Modules\Files\Http\AttachmentResource;
use App\Modules\Files\Models\Attachment;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Support\Facades\DB;

/**
 * `/app` booking shapes (M3 spec § 5; app `booking.dart`, `review.dart`).
 * Allow-lists: never partner payable, margin, partner phone or contact,
 * internal reasons, revisions, executive or anything about the partner's
 * reconfirmation. Status codes are snake_case (the app's wire layer maps
 * them to its camelCase enums).
 *
 *   - `Booking`: `{id, reference, eventId, serviceRequestId, serviceCategoryId,
 *     proposalId (null when accepted directly), source
 *     (`proposal` | `quotation`, M3b), partner, packageName, agreedAmount, status,
 *     serviceDate, startTime, location, payments: [], paymentNote,
 *     termsAndConditions[], cancellationTerms, inclusions[], requests[],
 *     createdAt, confirmedAt, completedAt, reviewId, statusMessage, version}`;
 *   - `partner` (`PartnerSnapshot`): owner `{partnerId, displayName, logoUrl,
 *     verified, rating, reviewCount}`; viewers `{partnerId, displayName,
 *     verified}` (mobile mock `_bookingView`). Never `contactPhone` (BD § 15 #3);
 *   - `requests[]` (`BookingChangeRequest`): `{id, type, message, status,
 *     createdAt, response}`;
 *   - `Review`: `{id, bookingId, eventId, rating, text, quality, punctuality,
 *     communication, overallExperience, photos[], careRating, careComment,
 *     source, createdAt, updatedAt}`.
 */
final class AppBookingPresenter
{
    /** U4: payments are handled outside CatApp. */
    public const PAYMENT_NOTE = 'CatApp will share payment details with you.';

    public const NO_CANCELLATION_TERMS = 'No specific cancellation terms were shared. CatApp will explain any charges before approving a cancellation.';

    public const MSG_PENDING = 'CatApp is confirming availability and booking details.';

    public const MSG_CONFIRMED = 'Confirmed by CatApp.';

    public const MSG_DISPUTED = "We're looking into it.";

    public const MSG_RESCHEDULE = 'CatApp is confirming the new arrangements with the partner.';

    public const MSG_MODIFICATION = 'Change requested. CatApp will confirm with the partner.';

    public const MSG_CANCELLATION = 'Cancellation requested. CatApp will review it against the cancellation terms.';

    public const MSG_CANCELLED = 'This booking was cancelled.';

    public const MSG_COMPLETED = 'Service completed. Thank you for booking with CatApp.';

    /**
     * Presents bookings with their related rows loaded in a few queries.
     *
     * @param  iterable<Booking>  $bookings
     * @return list<array<string, mixed>>
     */
    public static function bookings(iterable $bookings, bool $owner = true): array
    {
        $list = [];
        foreach ($bookings as $b) {
            $list[] = $b;
        }
        if ($list === []) {
            return [];
        }
        $ids = array_map(fn (Booking $b): string => $b->id, $list);
        $partnerIds = array_values(array_unique(array_map(fn (Booking $b): string => $b->partner_id, $list)));

        $partners = ServicePartner::query()->whereIn('id', $partnerIds)->get()->keyBy('id');
        $ratings = $owner ? PartnerRatings::forMany($partnerIds) : [];
        $requests = BookingChangeRequest::query()->whereIn('booking_id', $ids)->orderBy('created_at')->orderBy('id')->get()->groupBy('booking_id');
        /** @var array<string, string> $reviews */
        $reviews = Review::query()->whereIn('booking_id', $ids)->pluck('id', 'booking_id')->all();
        $terms = self::quotationTerms($list);

        $out = [];
        foreach ($list as $b) {
            /** @var ServicePartner|null $partner */
            $partner = $partners->get($b->partner_id);
            /** @var iterable<BookingChangeRequest> $bookingRequests */
            $bookingRequests = $requests->get($b->id, collect());
            $out[] = self::present(
                $b,
                $owner,
                $partner,
                $ratings[$b->partner_id] ?? ['rating' => null, 'reviewCount' => 0],
                $bookingRequests,
                $reviews[$b->id] ?? null,
                $terms["{$b->quotation_id}:{$b->quotation_version}"] ?? ['terms' => '', 'cancellationTerms' => ''],
            );
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function booking(Booking $booking, bool $owner = true): array
    {
        return self::bookings([$booking], $owner)[0];
    }

    /**
     * Customer-facing status (spec § 5): pending → `pending_confirmation`;
     * confirmed / preparation / in progress / disputed → `confirmed`;
     * reschedule requested → `modification_requested`; an open customer
     * modification request on a confirmed booking also shows
     * `modification_requested` (pending bookings stay pending, as in the
     * mobile mock); the rest as is.
     */
    public static function customerStatus(BookingStatus $status, bool $openModification = false): string
    {
        $base = match ($status) {
            BookingStatus::ConfirmationPending, BookingStatus::PartnerConfirmationPending => 'pending_confirmation',
            BookingStatus::Confirmed, BookingStatus::Preparation, BookingStatus::InProgress, BookingStatus::Disputed => 'confirmed',
            BookingStatus::RescheduleRequested => 'modification_requested',
            BookingStatus::CancellationRequested => 'cancellation_requested',
            BookingStatus::Cancelled => 'cancelled',
            BookingStatus::Completed => 'completed',
        };

        return $base === 'confirmed' && $openModification ? 'modification_requested' : $base;
    }

    /** Server-made `statusMessage` for the customer. */
    public static function statusMessage(BookingStatus $status, bool $openModification = false): string
    {
        return match (true) {
            $status === BookingStatus::Disputed => self::MSG_DISPUTED,
            $status === BookingStatus::CancellationRequested => self::MSG_CANCELLATION,
            $status === BookingStatus::Cancelled => self::MSG_CANCELLED,
            $status === BookingStatus::Completed => self::MSG_COMPLETED,
            $status === BookingStatus::RescheduleRequested => self::MSG_RESCHEDULE,
            $openModification => self::MSG_MODIFICATION,
            $status->isPending() => self::MSG_PENDING,
            default => self::MSG_CONFIRMED,
        };
    }

    /** @return array<string, mixed> */
    public static function changeRequest(BookingChangeRequest $c): array
    {
        return [
            'id' => $c->id,
            'type' => $c->type->value,
            'message' => $c->message,
            'status' => $c->status->value,
            'createdAt' => $c->created_at?->toIso8601ZuluString(),
            'response' => $c->response,
        ];
    }

    /** @return array<string, mixed> */
    public static function review(Review $r): array
    {
        $ids = $r->photo_attachment_ids;
        $photos = [];
        if ($ids !== []) {
            $found = Attachment::query()->whereIn('id', $ids)->get()->keyBy('id');
            foreach ($ids as $id) {
                $a = $found->get($id);
                if ($a instanceof Attachment) {
                    $photos[] = (new AttachmentResource($a, 'app'))->resolve();
                }
            }
        }

        return [
            'id' => $r->id,
            'bookingId' => $r->booking_id,
            'eventId' => $r->event_id,
            'rating' => $r->rating,
            'text' => $r->text,
            'quality' => $r->quality,
            'punctuality' => $r->punctuality,
            'communication' => $r->communication,
            'overallExperience' => $r->overall_experience,
            'photos' => $photos,
            'careRating' => $r->care_rating,
            'careComment' => $r->care_comment,
            'source' => $r->source->value,
            'createdAt' => $r->created_at?->toIso8601ZuluString(),
            'updatedAt' => $r->updated_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * @param  array{rating: float|null, reviewCount: int}  $rating
     * @param  iterable<BookingChangeRequest>  $requests
     * @param  array{terms: string, cancellationTerms: string}  $terms
     * @return array<string, mixed>
     */
    private static function present(Booking $b, bool $owner, ?ServicePartner $partner, array $rating, iterable $requests, ?string $reviewId, array $terms): array
    {
        $openModification = false;
        $presented = [];
        foreach ($requests as $c) {
            if ($c->status->isOpen() && $c->type === ChangeRequestType::Modification) {
                $openModification = true;
            }
            $presented[] = self::changeRequest($c);
        }

        $snapshot = [
            'partnerId' => $b->partner_id,
            'displayName' => $partner !== null ? $partner->business_name : '',
            'verified' => $partner !== null && $partner->verification_status === VerificationStatus::Verified,
        ];
        if ($owner) {
            $snapshot = [
                'partnerId' => $snapshot['partnerId'],
                'displayName' => $snapshot['displayName'],
                'logoUrl' => null,
                'verified' => $snapshot['verified'],
                'rating' => $rating['rating'],
                'reviewCount' => $rating['reviewCount'],
            ];
        }

        $cancellation = trim($terms['cancellationTerms']);

        return [
            'id' => $b->id,
            'reference' => $b->reference,
            'eventId' => $b->event_id,
            'serviceRequestId' => $b->service_request_id,
            'serviceCategoryId' => $b->service_category_id,
            'proposalId' => $b->proposal_id,
            'source' => $b->source,
            'partner' => $snapshot,
            'packageName' => $b->package_name,
            'agreedAmount' => $b->agreed_amount,
            'status' => self::customerStatus($b->status, $openModification),
            'serviceDate' => $b->dateString(),
            'startTime' => $b->start_time,
            'location' => $b->location !== '' ? $b->location : null,
            'payments' => [],
            'paymentNote' => self::PAYMENT_NOTE,
            'termsAndConditions' => self::lines($terms['terms']),
            'cancellationTerms' => $cancellation !== '' ? $cancellation : self::NO_CANCELLATION_TERMS,
            'inclusions' => $b->scope,
            'requests' => $presented,
            'createdAt' => $b->created_at?->toIso8601ZuluString(),
            'confirmedAt' => $b->confirmed_at?->toIso8601ZuluString(),
            'completedAt' => $b->completed_at?->toIso8601ZuluString(),
            'reviewId' => $owner ? $reviewId : null,
            'statusMessage' => self::statusMessage($b->status, $openModification),
            'version' => $b->version,
        ];
    }

    /**
     * `terms` and `cancellationTerms` of each booking's pinned quotation version.
     *
     * @param  list<Booking>  $bookings
     * @return array<string, array{terms: string, cancellationTerms: string}> keyed `"{quotationId}:{version}"`
     */
    private static function quotationTerms(array $bookings): array
    {
        $quotationIds = array_values(array_unique(array_map(fn (Booking $b): string => $b->quotation_id, $bookings)));
        $rows = DB::table('quotation_versions')->whereIn('quotation_id', $quotationIds)->get(['quotation_id', 'version', 'content']);

        $out = [];
        foreach ($rows as $row) {
            $content = is_string($row->content) ? json_decode($row->content, true) : null;
            $content = is_array($content) ? $content : [];
            $out["{$row->quotation_id}:{$row->version}"] = [
                'terms' => is_string($content['terms'] ?? null) ? $content['terms'] : '',
                'cancellationTerms' => is_string($content['cancellationTerms'] ?? null) ? $content['cancellationTerms'] : '',
            ];
        }

        return $out;
    }

    /** @return list<string> one entry per non-empty line (bullets stripped) */
    private static function lines(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim(preg_replace('/^\s*(?:[-*•]|\d+[.)])\s+/u', '', $line) ?? $line);
            if ($line !== '') {
                $out[] = $line;
            }
        }

        return $out;
    }
}
