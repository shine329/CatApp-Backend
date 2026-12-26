<?php

declare(strict_types=1);

namespace App\Modules\Events\Http\App;

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Comms\Support\Unread;
use App\Modules\Content\Domain\PublicImage;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\EventAttachments;
use App\Modules\Events\Support\EventCoordinates;
use App\Modules\Events\Support\JsonObject;
use App\Modules\Files\Models\Attachment;
use App\Modules\Proposals\Integration\CustomerOffers;
use App\Modules\Quotations\Integration\CustomerQuotations;
use App\Modules\Sourcing\Integration\CustomerInvitations;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * `/app` shapes (spec § 6.6): `AppEvent` (allow-list: never priority,
 * executive, lead source, verified-at, internal notes, files or activity),
 * `EventSummary`, `AppServiceRequest`, `AppActivityEntry`. Status codes are
 * the stored customer-facing snake_case codes (§ 6.3).
 */
final class AppEventPresenter
{
    public const REVIEWING = 'Our team is reviewing your requirements.';

    public const CANCELLED_BY_YOU = 'Cancelled at your request.';

    /** Event cancellation asked for while bookings are active (digest § 10.3; mobile mock). */
    public const CANCELLATION_REQUESTED = 'Cancellation requested. CatApp will review your bookings and the applicable terms with you.';

    /** Automatic task opened by that request (`AppEventCommands::requestCancellation`). */
    public const CANCELLATION_TASK = 'event-cancellation:';

    public const RATE_EXPERIENCE = 'Rate your experience';

    /**
     * @param  list<array{attachment: Attachment, addedByType: string, addedById: string|null, serviceCategoryId: string|null}>|null  $links
     * @return array<string, mixed>
     */
    public static function event(Event $e, string $accountId, ?array $links = null): array
    {
        $links ??= EventAttachments::forEvents([$e->id], customerVisibleOnly: true)[$e->id] ?? [];
        $active = $e->relationLoaded('serviceRequests')
            ? $e->serviceRequests->filter(fn (ServiceRequest $sr): bool => ! $sr->isCancelled())->values()
            : $e->serviceRequests()->whereNull('cancelled_at')->get();

        $serviceAnswers = [];
        foreach ($active as $sr) {
            $serviceAnswers[$sr->service_category_id] = JsonObject::out($sr->answers);
        }

        return [
            'id' => $e->id,
            'ownerId' => $accountId,
            'reference' => $e->reference,
            'name' => $e->name,
            'categoryId' => $e->category_id ?? '',
            'customCategoryName' => $e->custom_category_name,
            'date' => $e->dateString(),
            'dateUndecided' => $e->date_undecided,
            'dateFlexible' => $e->date_flexible,
            'alternativeDates' => $e->alternative_dates,
            'startTime' => $e->start_time,
            'endTime' => $e->end_time,
            'guestCount' => $e->guest_count,
            'location' => $e->location,
            ...EventCoordinates::present($e),
            'locationUndecided' => $e->location_undecided,
            'venueName' => $e->venue_name,
            'venueKind' => $e->venue_kind->value,
            'venueAddress' => $e->venue_address,
            'otherServicesNote' => $e->other_services_note,
            'setting' => $e->setting->value,
            'description' => $e->description,
            'categoryAnswers' => JsonObject::out($e->category_answers),
            'budget' => [
                'mode' => $e->budget_mode->value,
                'amount' => $e->budget_amount,
                'rangeMin' => $e->budget_min,
                'rangeMax' => $e->budget_max,
                'flexible' => $e->budget_flexible,
            ],
            'serviceCategoryIds' => array_values($active->map(fn (ServiceRequest $sr): string => $sr->service_category_id)->all()),
            'needsServiceHelp' => $e->needs_service_help,
            'serviceAnswers' => $serviceAnswers === [] ? new stdClass : $serviceAnswers,
            'attachments' => EventAttachments::present($links, 'app'),
            'status' => $e->status_customer,
            'statusMessage' => self::statusMessage($e),
            'createdAt' => $e->created_at?->toIso8601ZuluString(),
            'updatedAt' => $e->updated_at?->toIso8601ZuluString(),
            'submittedAt' => $e->submitted_at?->toIso8601ZuluString(),
            'wizardStep' => $e->wizard_step,
            'myRole' => 'owner',
            'coverImageUrl' => PublicImage::present($e->category?->cover_image_url),
            'version' => $e->version,
        ];
    }

    /**
     * § 6.3 `statusMessage`. Staff notes first; then an open customer
     * cancellation request (M3: the event has active bookings, so staff
     * review it — task `event-cancellation:{id}`).
     */
    public static function statusMessage(Event $e): ?string
    {
        if ($e->customer_visible_notes !== null && trim($e->customer_visible_notes) !== '') {
            return $e->customer_visible_notes;
        }
        if ($e->isOpen() && self::cancellationRequested($e->id)) {
            return self::CANCELLATION_REQUESTED;
        }

        return match (true) {
            in_array($e->status_customer, ['submitted', 'under_review'], true) => self::REVIEWING,
            $e->status_customer === 'cancelled' && $e->cancelled_by === 'customer' => self::CANCELLED_BY_YOU,
            default => null,
        };
    }

    /**
     * `AppServiceRequest`. With a live acceptance (M2 spec § 7.6):
     * `acceptedProposalId` and "Accepted in {title} – awaiting confirmation.";
     * `acceptedQuotationId` (M3b, below). M3: `bookingId` = the
     * service's booking that is not cancelled; once that booking is confirmed
     * (or later), the message becomes "Booked with {partner}." (mobile mock).
     *
     * M3b: a quotation accepted directly sets `acceptedQuotationId` ("You
     * accepted {package} – awaiting confirmation."); `customerQuotationCount`
     * = customer-visible quotations; with some, and no acceptance or booking,
     * the message is "{n} quotation(s) ready to compare.".
     *
     * @param  array{proposalId: string|null, quotationId?: string|null, title: string}|null  $accepted  the service request's unreleased acceptance
     * @param  list<array<string, mixed>>  $invitations  partners invited for this service (`CustomerInvitations`)
     * @param  array{id: string, status: string, partnerName: string}|null  $booking  the service's live booking
     * @return array<string, mixed>
     */
    public static function serviceRequest(ServiceRequest $sr, ?array $accepted = null, array $invitations = [], ?array $booking = null, int $quotationCount = 0): array
    {
        $status = $booking !== null ? BookingStatus::tryFrom($booking['status']) : null;
        $direct = $accepted !== null && ($accepted['quotationId'] ?? null) !== null;
        $message = match (true) {
            $status !== null && $status !== BookingStatus::CancellationRequested && ! $status->isPending() && $status->isActive() => "Booked with {$booking['partnerName']}.",
            $direct => 'You accepted '.($accepted['title'] !== '' ? $accepted['title'] : 'a quotation').' – awaiting confirmation.',
            $accepted !== null => "Accepted in {$accepted['title']} – awaiting confirmation.",
            $booking === null && ! $sr->isCancelled() && $quotationCount > 0 => $quotationCount === 1 ? '1 quotation ready to compare.' : "{$quotationCount} quotations ready to compare.",
            default => null,
        };

        return [
            'id' => $sr->id,
            'eventId' => $sr->event_id,
            'serviceCategoryId' => $sr->service_category_id,
            'status' => $sr->status_customer,
            'answers' => JsonObject::out($sr->answers),
            'statusMessage' => $message,
            'preferredPartnerId' => $sr->preferred_partner_id,
            'acceptedQuotationId' => $accepted['quotationId'] ?? null,
            'acceptedProposalId' => $accepted['proposalId'] ?? null,
            'bookingId' => $booking['id'] ?? null,
            'customerQuotationCount' => $quotationCount,
            'alternativePartnerRequested' => $sr->alternative_partner_requested,
            'invitations' => $invitations,
            'createdAt' => $sr->created_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * Service requests shown to the customer: none for drafts (§ 6.6), else all, sort order.
     *
     * @return list<array<string, mixed>>
     */
    public static function serviceRequests(Event $e): array
    {
        if ($e->is_draft) {
            return [];
        }
        $srs = $e->relationLoaded('serviceRequests') ? $e->serviceRequests : $e->serviceRequests()->get();
        $accepted = CustomerOffers::acceptedByServiceRequest($e->id);
        $invitations = CustomerInvitations::byServiceRequest($e->id);
        $bookings = self::liveBookings($e->id);
        $quotations = CustomerQuotations::visibleCountsByServiceRequest($e->id);

        return array_values($srs->map(fn (ServiceRequest $sr): array => self::serviceRequest($sr, $accepted[$sr->id] ?? null, $invitations[$sr->id] ?? [], $bookings[$sr->id] ?? null, $quotations[$sr->id] ?? 0))->all());
    }

    /**
     * The event's bookings that are not cancelled, by service request (at
     * most one per service, partial unique; the newest wins otherwise).
     *
     * @return array<string, array{id: string, status: string, partnerName: string}>
     */
    public static function liveBookings(string $eventId): array
    {
        $rows = DB::table('bookings')
            ->join('service_partners', 'service_partners.id', '=', 'bookings.partner_id')
            ->where('bookings.event_id', $eventId)
            ->where('bookings.status', '<>', BookingStatus::Cancelled->value)
            ->orderBy('bookings.created_at')
            ->orderBy('bookings.id')
            ->get(['bookings.id', 'bookings.service_request_id', 'bookings.status', 'service_partners.business_name']);

        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->service_request_id] = ['id' => (string) $r->id, 'status' => (string) $r->status, 'partnerName' => (string) $r->business_name];
        }

        return $out;
    }

    /** An open customer cancellation request for the event (task `event-cancellation:{id}`). */
    public static function cancellationRequested(string $eventId): bool
    {
        return DB::table('tasks')->where('auto_key', self::CANCELLATION_TASK.$eventId)->whereIn('status', TaskStatus::openValues())->exists();
    }

    /** Completed bookings of the event that have no review yet ("Rate your experience"). */
    public static function unreviewedCompletedBookings(string $eventId): int
    {
        return DB::table('bookings')
            ->leftJoin('reviews', 'reviews.booking_id', '=', 'bookings.id')
            ->where('bookings.event_id', $eventId)
            ->where('bookings.status', BookingStatus::Completed->value)
            ->whereNull('reviews.id')
            ->count();
    }

    /**
     * `EventSummary` list item. `availableQuotationCount` = packages of live,
     * unexpired proposals the customer can respond to; with any, and a service
     * showing `quotations_available`, `pendingActions` gains "Review {n}
     * option(s)" (M2 spec § 7.6). M3b: plus the customer-visible quotations,
     * and "Compare {n} quotation(s) for {service}" per service that has some
     * and no acceptance or booking.
     *
     * @param  list<array{attachment: Attachment, addedByType: string, addedById: string|null, serviceCategoryId: string|null}>|null  $links
     * @return array<string, mixed>
     */
    public static function summary(Event $e, string $accountId, ?array $links = null): array
    {
        $pending = [];
        if ($e->is_draft) {
            $pending[] = 'Finish and submit your request';
        }
        if ($e->status_customer === 'clarification_required') {
            $pending[] = "Reply to CatApp's question";
        }
        $serviceRequests = self::serviceRequests($e);
        $options = $e->is_draft ? 0 : CustomerOffers::availableOptionCount($e->id, BusinessDate::today());
        if ($options > 0 && array_filter($serviceRequests, fn (array $sr): bool => $sr['status'] === 'quotations_available') !== []) {
            $pending[] = $options === 1 ? 'Review 1 option' : "Review {$options} options";
        }
        // M3b: customer-visible quotations count as options too; one "Compare" prompt per service without a booking.
        $quotations = 0;
        foreach ($serviceRequests as $sr) {
            $n = (int) $sr['customerQuotationCount'];
            $quotations += $n;
            if ($n > 0 && $sr['bookingId'] === null && $sr['acceptedProposalId'] === null && $sr['acceptedQuotationId'] === null) {
                $service = CatalogNames::service((string) $sr['serviceCategoryId']);
                $pending[] = $n === 1 ? "Compare 1 quotation for {$service}" : "Compare {$n} quotations for {$service}";
            }
        }
        // M3: no payment actions (user decision U4); one review prompt for completed, unreviewed bookings.
        if (! $e->is_draft && self::unreviewedCompletedBookings($e->id) > 0) {
            $pending[] = self::RATE_EXPERIENCE;
        }

        return [
            'event' => self::event($e, $accountId, $links),
            'serviceRequests' => $serviceRequests,
            'availableQuotationCount' => $options + $quotations,
            'pendingActions' => $pending,
            'unreadMessages' => $e->is_draft ? 0 : Unread::forEvent($e->id),
        ];
    }

    /** @return array<string, mixed> */
    public static function activity(ActivityEntry $a, string $customerId): array
    {
        return [
            'id' => $a->id,
            'eventId' => $a->event_id,
            'title' => $a->title,
            'detail' => $a->detail,
            'actor' => $a->actor_kind === 'customer' && $a->actor_id === $customerId ? 'You' : 'CatApp',
            'at' => $a->created_at->toIso8601ZuluString(),
        ];
    }
}
