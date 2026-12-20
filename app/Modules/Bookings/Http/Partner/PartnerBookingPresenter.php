<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Http\Partner;

use App\Modules\Bookings\Domain\RevisionKind;
use App\Modules\Bookings\Http\Admin\BookingPresenter;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\BookingRevision;
use App\Modules\Bookings\Models\Review;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Bookings\Support\CapacityConflict;
use App\Modules\Catalog\Http\Admin\FormSchemaResource;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Customers\Http\Admin\UserRef;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\JsonObject;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\PartnerRequestViews;
use Illuminate\Database\Eloquent\Collection;

/**
 * Partner view of bookings (M3 spec § 4.2, digest § 4.3; mock
 * `bookingRow(partnerView)` and `bookingDetail(partnerView)`). The partner
 * never sees CatApp's margin, the customer's price, the customer's identity
 * or contact details, or the exact venue before the booking is confirmed:
 *
 *   - `agreedAmount` and `partnerPayable` are both the partner payable; no `margin`;
 *   - customer `"CatApp customer"` (rows) / `"CatApp customer ({eventRef})"` (detail),
 *     event name `"{category} · {eventRef}"`, no customer id;
 *   - location (and the event's location) only approximate — the last
 *     comma-separated part — until the booking is confirmed-like; venue name
 *     likewise hidden;
 *   - revisions: `byName "CatApp"` (and no `byId`) unless written by one of
 *     the partner's own users; customer price, margin and customer keys
 *     stripped from `before`/`after`; `created` → "Booking created",
 *     `scope_change` → "Scope changed", `partner_replaced` → "Partner changed"
 *     (no figures); reasons hidden on those kinds and on status changes into or
 *     out of a cancellation request, a cancellation or a dispute;
 *   - `cancellationReason` → "Cancellation requested"; no dispute reason;
 *   - no customer change requests; a review without care fields or customer name;
 *   - `coordinator` = the executive's name, else "CatApp care team".
 */
final class PartnerBookingPresenter
{
    public const CUSTOMER = 'CatApp customer';

    public const CARE_TEAM = 'CatApp care team';

    /** Revision keys partners never see (mock `PARTNER_HIDDEN_KEYS` + the margin and customer ids). */
    private const HIDDEN_KEYS = [
        'agreedAmount', 'commission', 'margin', 'advanceRequired', 'amountDelta',
        'customer', 'customerId', 'customerName', 'customerPhone', 'customerEmail',
    ];

    /** Statuses whose revision reasons may carry the customer's words. */
    private const PRIVATE_REASON_STATUSES = ['cancellation_requested', 'cancelled', 'disputed'];

    /**
     * Partner `BookingRow`s: `{id, reference, eventId, eventReference,
     * eventName, customerName, serviceCategoryId, serviceName, partnerId,
     * partnerName, serviceDate?, startTime?, location, agreedAmount,
     * partnerPayable, status, partnerReconfirmed, completedByPartnerAt?,
     * executive?, version}`.
     *
     * @param  iterable<Booking>  $bookings
     * @return list<array<string, mixed>>
     */
    public static function rows(iterable $bookings): array
    {
        $list = [];
        foreach ($bookings as $b) {
            $list[] = $b;
        }
        if ($list === []) {
            return [];
        }
        $events = Event::query()->whereIn('id', array_values(array_unique(array_map(fn (Booking $b): string => $b->event_id, $list))))
            ->get(['id', 'reference', 'category_id', 'custom_category_name', 'assigned_executive_id'])->keyBy('id');
        $categories = CatalogNames::eventCategories(array_values(array_filter($events->map(fn (Event $e): ?string => $e->category_id)->all())));
        $partners = ServicePartner::query()->whereIn('id', array_values(array_unique(array_map(fn (Booking $b): string => $b->partner_id, $list))))->pluck('business_name', 'id');
        $services = CatalogNames::services(array_map(fn (Booking $b): string => $b->service_category_id, $list));
        $execIds = [];
        foreach ($list as $b) {
            $id = $b->assigned_executive_id ?? $events->get($b->event_id)?->assigned_executive_id;
            if ($id !== null) {
                $execIds[$id] = true;
            }
        }
        $executives = $execIds === [] ? new Collection : User::query()->whereIn('id', array_keys($execIds))->get()->keyBy('id');

        $out = [];
        foreach ($list as $b) {
            /** @var Event|null $e */
            $e = $events->get($b->event_id);
            $execId = $b->assigned_executive_id ?? $e?->assigned_executive_id;
            /** @var User|null $exec */
            $exec = $execId !== null ? $executives->get($execId) : null;
            $out[] = array_filter([
                'id' => $b->id,
                'reference' => $b->reference,
                'eventId' => $b->event_id,
                'eventReference' => (string) $e?->reference,
                'eventName' => self::eventName($e, $categories),
                'customerName' => self::CUSTOMER,
                'serviceCategoryId' => $b->service_category_id,
                'serviceName' => $services[$b->service_category_id] ?? $b->service_category_id,
                'partnerId' => $b->partner_id,
                'partnerName' => (string) $partners->get($b->partner_id, ''),
                'serviceDate' => $b->dateString(),
                'startTime' => $b->start_time,
                'location' => self::location($b, $b->location),
                'agreedAmount' => $b->partner_payable,
                'partnerPayable' => $b->partner_payable,
                'status' => $b->status->value,
                'partnerReconfirmed' => $b->partner_reconfirmed,
                'completedByPartnerAt' => $b->completed_by_partner_at?->toIso8601ZuluString(),
                'executive' => UserRef::of($exec),
                'version' => $b->version,
            ], fn ($v): bool => $v !== null);
        }

        return $out;
    }

    /**
     * Partner `BookingDetail`: `{booking, row, event, customer, partner,
     * quotationVersion?, serviceRequirements, conflict, permissions,
     * coordinator, review}`.
     *
     * @return array<string, mixed>
     */
    public static function detail(Booking $booking): array
    {
        $booking->load(['revisions', 'review']);
        $event = Event::query()->findOrFail($booking->event_id);
        $partner = ServicePartner::query()->findOrFail($booking->partner_id);
        $sr = ServiceRequest::query()->findOrFail($booking->service_request_id);
        $qv = Quotation::query()->find($booking->quotation_id)?->versionRow($booking->quotation_version);
        $schema = FormSchema::query()->where('schema_key', $sr->form_schema_key)->where('version', $sr->schema_version)->first();
        $categories = CatalogNames::eventCategories($event->category_id !== null ? [$event->category_id] : []);
        $confirmed = $booking->status->confirmedLike();
        $execId = BookingEffects::executiveId($booking);
        $exec = $execId !== null ? User::query()->find($execId) : null;

        return [
            'booking' => self::booking($booking),
            'row' => self::rows([$booking])[0],
            'event' => array_filter([
                'id' => $event->id,
                'reference' => $event->reference,
                'name' => self::eventName($event, $categories),
                'date' => $event->dateString(),
                'startTime' => $event->start_time,
                'location' => $confirmed ? $event->location : PartnerRequestViews::approximateLocation($event->location),
                'venueName' => $confirmed ? $event->venue_name : null,
                'guestCount' => $event->guest_count,
            ], fn ($v): bool => $v !== null),
            'customer' => ['id' => '', 'name' => self::CUSTOMER." ({$event->reference})"],
            'partner' => [
                'id' => $partner->id,
                'businessName' => $partner->business_name,
                'contactName' => $partner->contact_name,
                'phone' => $partner->phone,
                'city' => $partner->city,
                'dailyCapacity' => $partner->daily_capacity,
            ],
            'quotationVersion' => $qv !== null ? [...$qv->content, 'version' => $qv->version] : null,
            'serviceRequirements' => [
                'answers' => JsonObject::out($sr->answers),
                'notes' => $sr->notes,
                'schema' => $schema !== null ? (new FormSchemaResource($schema))->resolve() : null,
            ],
            'conflict' => $booking->status->isActive() ? CapacityConflict::for($booking) : null,
            'permissions' => ['confirm' => false, 'manage' => false, 'seeFinance' => true],
            'coordinator' => ['name' => $exec !== null ? $exec->name : self::CARE_TEAM],
            'review' => $booking->review !== null ? self::review($booking) : null,
        ];
    }

    /**
     * The redacted `Booking` object (see the class comment).
     *
     * @return array<string, mixed>
     */
    public static function booking(Booking $b): array
    {
        $out = BookingPresenter::booking($b, seeFinance: false);
        unset($out['customerId'], $out['disputeReason'], $out['revisions']);
        $out['agreedAmount'] = $b->partner_payable;
        $out['partnerPayable'] = $b->partner_payable;
        $out['location'] = self::location($b, $b->location);
        if ($b->cancellation_reason !== null) {
            $out['cancellationReason'] = 'Cancellation requested';
        }
        $own = array_flip(User::query()->where('partner_id', $b->partner_id)->pluck('id')->all());
        $revisions = $b->relationLoaded('revisions') ? $b->revisions : $b->revisions()->get();
        $out['revisions'] = array_values($revisions->map(fn (BookingRevision $r): array => self::revision($r, isset($own[(string) $r->by_id])))->all());

        return $out;
    }

    /** @return array<string, mixed> */
    private static function revision(BookingRevision $r, bool $byOwnUser): array
    {
        $out = BookingPresenter::revision($r);
        if (! $byOwnUser) {
            $out['byName'] = 'CatApp';
            unset($out['byId']);
        }
        $hideReason = false;
        $hideValues = false;
        switch ($r->kind) {
            case RevisionKind::Created:
                $out['summary'] = 'Booking created';
                $hideReason = true;
                break;
            case RevisionKind::ScopeChange:
                $out['summary'] = 'Scope changed';
                $hideReason = true;
                break;
            case RevisionKind::PartnerReplaced:
                $out['summary'] = 'Partner changed';
                $hideReason = true;
                $hideValues = true;
                break;
            case RevisionKind::Status:
                $statuses = [$r->before['status'] ?? null, $r->after['status'] ?? null];
                $hideReason = array_intersect($statuses, self::PRIVATE_REASON_STATUSES) !== [];
                break;
            default:
                break;
        }
        if ($hideReason) {
            unset($out['reason']);
        }
        foreach (['before', 'after'] as $key) {
            if (! isset($out[$key]) || ! is_array($out[$key])) {
                continue;
            }
            $values = $hideValues ? [] : array_diff_key($out[$key], array_flip(self::HIDDEN_KEYS));
            if ($values === []) {
                unset($out[$key]);
            } else {
                $out[$key] = $values;
            }
        }

        return $out;
    }

    /**
     * The booking's review as the partner sees it: ratings and text, no
     * customer identity and no care fields (spec § 2.4).
     *
     * @return array<string, mixed>
     */
    private static function review(Booking $b): array
    {
        /** @var Review $r */
        $r = $b->review;

        return [
            'id' => $r->id,
            'bookingId' => $r->booking_id,
            'rating' => $r->rating,
            'text' => $r->text,
            'quality' => $r->quality,
            'punctuality' => $r->punctuality,
            'communication' => $r->communication,
            'overallExperience' => $r->overall_experience,
            'verified' => $r->verified,
            'createdAt' => $r->created_at?->toIso8601ZuluString(),
            'updatedAt' => $r->updated_at?->toIso8601ZuluString(),
        ];
    }

    /** The exact location once confirmed-like, else the approximate one. */
    private static function location(Booking $b, string $location): string
    {
        return $b->status->confirmedLike() ? $location : PartnerRequestViews::approximateLocation($location);
    }

    /** @param  array<string, string>  $categories */
    private static function eventName(?Event $e, array $categories): string
    {
        $category = $e?->category_id !== null ? ($categories[$e->category_id] ?? '') : (string) $e?->custom_category_name;
        if ($category === '') {
            $category = 'Event';
        }

        return "{$category} · ".(string) $e?->reference;
    }
}
