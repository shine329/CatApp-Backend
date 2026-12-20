<?php

declare(strict_types=1);

namespace App\Modules\Events\Http\App;

use App\Modules\Content\Domain\PublicImage;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\EventAttachments;
use App\Modules\Events\Support\EventCoordinates;
use App\Modules\Events\Support\JsonObject;
use App\Modules\Files\Models\Attachment;
use App\Modules\Proposals\Integration\CustomerOffers;
use App\Modules\Sourcing\Integration\CustomerInvitations;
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

    /** § 6.3 `statusMessage`. Pending cancellation requests arrive with bookings (M3). */
    public static function statusMessage(Event $e): ?string
    {
        if ($e->customer_visible_notes !== null && trim($e->customer_visible_notes) !== '') {
            return $e->customer_visible_notes;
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
     * `acceptedQuotationId` is retired (always null), `bookingId` arrives in M3.
     *
     * @param  array{proposalId: string, title: string}|null  $accepted  the service request's unreleased acceptance
     * @param  list<array<string, mixed>>  $invitations  partners invited for this service (`CustomerInvitations`)
     * @return array<string, mixed>
     */
    public static function serviceRequest(ServiceRequest $sr, ?array $accepted = null, array $invitations = []): array
    {
        return [
            'id' => $sr->id,
            'eventId' => $sr->event_id,
            'serviceCategoryId' => $sr->service_category_id,
            'status' => $sr->status_customer,
            'answers' => JsonObject::out($sr->answers),
            'statusMessage' => $accepted !== null ? "Accepted in {$accepted['title']} – awaiting confirmation." : null,
            'preferredPartnerId' => $sr->preferred_partner_id,
            'acceptedQuotationId' => null,
            'acceptedProposalId' => $accepted['proposalId'] ?? null,
            'bookingId' => null,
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

        return array_values($srs->map(fn (ServiceRequest $sr): array => self::serviceRequest($sr, $accepted[$sr->id] ?? null, $invitations[$sr->id] ?? []))->all());
    }

    /**
     * `EventSummary` list item. `availableQuotationCount` = packages of live,
     * unexpired proposals the customer can respond to; with any, and a service
     * showing `quotations_available`, `pendingActions` gains "Review {n}
     * option(s)" (M2 spec § 7.6).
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

        return [
            'event' => self::event($e, $accountId, $links),
            'serviceRequests' => $serviceRequests,
            'availableQuotationCount' => $options,
            'pendingActions' => $pending,
            'unreadMessages' => 0,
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
