<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Http\Admin;

use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\BookingChangeRequest;
use App\Modules\Bookings\Models\BookingRevision;
use App\Modules\Bookings\Models\Review;
use App\Modules\Bookings\Support\CapacityConflict;
use App\Modules\Catalog\Http\Admin\FormSchemaResource;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Customers\Http\Admin\UserRef;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\JsonObject;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Quotations\Models\Quotation;
use Illuminate\Database\Eloquent\Collection;

/**
 * Staff booking read models (M3 spec § 4.3; console `BookingRow` /
 * `BookingDetail` without payments, settlements and refunds). JSON is an
 * allow-list in camelCase; money in paise.
 *
 *   - `partnerPayable` and `margin` appear only for viewers with
 *     `internal.finance.view` (rows and the booking object);
 *   - customer phone / email only with `customers.contact.view`.
 *
 * `rows()` batches its lookups; other modules (event workspace, customer
 * and partner detail) list bookings through it.
 */
final class BookingPresenter
{
    /**
     * Console `BookingRow`: `{id, reference, eventId, eventReference, eventName,
     * customerName, serviceCategoryId, serviceName, partnerId, partnerName,
     * serviceDate?, startTime?, location, agreedAmount, status,
     * partnerReconfirmed, executive?, partnerPayable?, margin?, version}`.
     *
     * @param  iterable<Booking>  $bookings
     * @return list<array<string, mixed>>
     */
    public static function rows(iterable $bookings, User $viewer): array
    {
        $list = [];
        foreach ($bookings as $b) {
            $list[] = $b;
        }
        if ($list === []) {
            return [];
        }
        $events = Event::query()->whereIn('id', array_unique(array_map(fn (Booking $b): string => $b->event_id, $list)))
            ->get(['id', 'reference', 'name', 'customer_id', 'assigned_executive_id'])->keyBy('id');
        $customers = Customer::query()->whereIn('id', array_unique(array_map(fn (Booking $b): string => $b->customer_id, $list)))->pluck('name', 'id');
        $partners = ServicePartner::query()->whereIn('id', array_unique(array_map(fn (Booking $b): string => $b->partner_id, $list)))->pluck('business_name', 'id');
        $services = CatalogNames::services(array_map(fn (Booking $b): string => $b->service_category_id, $list));
        $execIds = [];
        foreach ($list as $b) {
            $e = $events->get($b->event_id);
            $id = $b->assigned_executive_id ?? $e?->assigned_executive_id;
            if ($id !== null) {
                $execIds[$id] = true;
            }
        }
        $executives = $execIds === [] ? new Collection : User::query()->whereIn('id', array_keys($execIds))->get()->keyBy('id');
        $seeFinance = $viewer->hasAnyPermission('internal.finance.view');

        $out = [];
        foreach ($list as $b) {
            /** @var Event|null $e */
            $e = $events->get($b->event_id);
            $execId = $b->assigned_executive_id ?? $e?->assigned_executive_id;
            /** @var User|null $exec */
            $exec = $execId !== null ? $executives->get($execId) : null;
            $row = [
                'id' => $b->id,
                'reference' => $b->reference,
                'eventId' => $b->event_id,
                'eventReference' => (string) $e?->reference,
                'eventName' => (string) $e?->name,
                'customerName' => (string) $customers->get($b->customer_id, ''),
                'serviceCategoryId' => $b->service_category_id,
                'serviceName' => $services[$b->service_category_id] ?? $b->service_category_id,
                'partnerId' => $b->partner_id,
                'partnerName' => (string) $partners->get($b->partner_id, ''),
                'serviceDate' => $b->dateString(),
                'startTime' => $b->start_time,
                'location' => $b->location,
                'agreedAmount' => $b->agreed_amount,
                'status' => $b->status->value,
                'partnerReconfirmed' => $b->partner_reconfirmed,
                'executive' => UserRef::of($exec),
                'version' => $b->version,
            ];
            if ($seeFinance) {
                $row['partnerPayable'] = $b->partner_payable;
                $row['margin'] = $b->margin;
            }
            $out[] = array_filter($row, fn ($v): bool => $v !== null);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function row(Booking $booking, User $viewer): array
    {
        return self::rows([$booking], $viewer)[0];
    }

    /**
     * Console `BookingDetail` (spec § 4.3): `{booking, row, event, customer,
     * partner, quotationVersion?, serviceRequirements, conflict,
     * permissions{confirm, manage, seeFinance}, changeRequests[], review}`.
     *
     * @return array<string, mixed>
     */
    public static function detail(Booking $booking, User $viewer): array
    {
        $booking->load(['revisions', 'changeRequests', 'review']);
        $seeFinance = $viewer->hasAnyPermission('internal.finance.view');
        $seeContact = $viewer->hasAnyPermission('customers.contact.view');
        $event = Event::query()->findOrFail($booking->event_id);
        $customer = Customer::query()->findOrFail($booking->customer_id);
        $partner = ServicePartner::query()->findOrFail($booking->partner_id);
        $sr = ServiceRequest::query()->findOrFail($booking->service_request_id);
        $qv = Quotation::query()->find($booking->quotation_id)?->versionRow($booking->quotation_version);
        $schema = FormSchema::query()->where('schema_key', $sr->form_schema_key)->where('version', $sr->schema_version)->first();

        return [
            'booking' => self::booking($booking, $seeFinance),
            'row' => self::row($booking, $viewer),
            'event' => [
                'id' => $event->id,
                'reference' => $event->reference,
                'name' => $event->name,
                'date' => $event->dateString(),
                'startTime' => $event->start_time,
                'location' => $event->location,
                'venueName' => $event->venue_name,
                'guestCount' => $event->guest_count,
            ],
            'customer' => array_filter([
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $seeContact ? $customer->phone_e164 : null,
                'email' => $seeContact ? $customer->email : null,
            ], fn ($v): bool => $v !== null),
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
            'permissions' => [
                'confirm' => $viewer->hasAnyPermission('bookings.confirm'),
                'manage' => $viewer->hasAnyPermission('bookings.manage'),
                'seeFinance' => $seeFinance,
            ],
            'changeRequests' => array_values($booking->changeRequests->map(fn (BookingChangeRequest $c): array => self::changeRequest($c))->all()),
            'review' => $booking->review !== null ? self::review($booking->review, $customer->name) : null,
        ];
    }

    /**
     * Console `Booking` (staff view). Revisions come from the loaded
     * `revisions` relation (loaded here when missing).
     *
     * @return array<string, mixed>
     */
    public static function booking(Booking $b, bool $seeFinance): array
    {
        $out = [
            'id' => $b->id,
            'reference' => $b->reference,
            'eventId' => $b->event_id,
            'customerId' => $b->customer_id,
            'serviceRequestId' => $b->service_request_id,
            'serviceCategoryId' => $b->service_category_id,
            'partnerId' => $b->partner_id,
            'acceptedLineId' => $b->accepted_line_id,
            'source' => $b->source,
            'proposalId' => $b->proposal_id,
            'proposalVersion' => $b->proposal_version,
            'proposalLineId' => $b->proposal_line_id,
            'quotationId' => $b->quotation_id,
            'quotationVersion' => $b->quotation_version,
            'decisionId' => $b->decision_id,
            'packageName' => $b->package_name,
            'scope' => $b->scope,
            'selectedOptionalIds' => $b->selected_optional_ids,
            'serviceDate' => $b->dateString(),
            'startTime' => $b->start_time,
            'location' => $b->location,
            'agreedAmount' => $b->agreed_amount,
            'status' => $b->status->value,
            'statusBeforeCancellation' => $b->status_before_cancellation?->value,
            'partnerAvailabilityReconfirmed' => $b->partner_reconfirmed,
            'partnerConfirmedAt' => $b->partner_confirmed_at?->toIso8601ZuluString(),
            'confirmedAt' => $b->confirmed_at?->toIso8601ZuluString(),
            'confirmedById' => $b->confirmed_by_id,
            'completedAt' => $b->completed_at?->toIso8601ZuluString(),
            'completedByPartnerAt' => $b->completed_by_partner_at?->toIso8601ZuluString(),
            'completionNote' => $b->completion_note,
            'cancelledAt' => $b->cancelled_at?->toIso8601ZuluString(),
            'cancellationReason' => $b->cancellation_reason,
            'disputeReason' => $b->dispute_reason,
            'assignedExecutiveId' => $b->assigned_executive_id,
            'revisions' => array_values(($b->relationLoaded('revisions') ? $b->revisions : $b->revisions()->get())->map(fn (BookingRevision $r): array => self::revision($r))->all()),
            'documents' => [],
            'createdAt' => $b->created_at?->toIso8601ZuluString(),
            'updatedAt' => $b->updated_at?->toIso8601ZuluString(),
            'version' => $b->version,
        ];
        if ($seeFinance) {
            $out['partnerPayable'] = $b->partner_payable;
            $out['margin'] = $b->margin;
        }

        return array_filter($out, fn ($v): bool => $v !== null);
    }

    /**
     * Console `BookingRevision`: `{id, kind, summary, before?, after?, byKind, byId?, byName, at, reason?}`.
     *
     * @return array<string, mixed>
     */
    public static function revision(BookingRevision $r): array
    {
        return array_filter([
            'id' => $r->id,
            'kind' => $r->kind->value,
            'summary' => $r->summary,
            'before' => $r->before,
            'after' => $r->after,
            'byKind' => $r->by_kind,
            'byId' => $r->by_id,
            'byName' => $r->by_name,
            'at' => $r->created_at->toIso8601ZuluString(),
            'reason' => $r->reason,
        ], fn ($v): bool => $v !== null);
    }

    /**
     * `ChangeRequest` (staff view): `{id, bookingId, customerId, type, message,
     * status, response, decidedById, decidedAt, createdAt, updatedAt}`.
     *
     * @return array<string, mixed>
     */
    public static function changeRequest(BookingChangeRequest $c): array
    {
        return [
            'id' => $c->id,
            'bookingId' => $c->booking_id,
            'customerId' => $c->customer_id,
            'type' => $c->type->value,
            'message' => $c->message,
            'status' => $c->status->value,
            'response' => $c->response,
            'decidedById' => $c->decided_by_id,
            'decidedAt' => $c->decided_at?->toIso8601ZuluString(),
            'createdAt' => $c->created_at?->toIso8601ZuluString(),
            'updatedAt' => $c->updated_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * `Review` (staff view, everything incl. care fields): `{id, bookingId,
     * partnerId, eventId, customerId, customerName, source, rating, text,
     * quality, punctuality, communication, overallExperience,
     * photoAttachmentIds, careRating, careComment, verified, recordedById,
     * createdAt, updatedAt}`.
     *
     * @return array<string, mixed>
     */
    public static function review(Review $r, ?string $customerName = null): array
    {
        return [
            'id' => $r->id,
            'bookingId' => $r->booking_id,
            'partnerId' => $r->partner_id,
            'eventId' => $r->event_id,
            'customerId' => $r->customer_id,
            'customerName' => $customerName ?? (string) Customer::query()->whereKey($r->customer_id)->value('name'),
            'source' => $r->source->value,
            'rating' => $r->rating,
            'text' => $r->text,
            'quality' => $r->quality,
            'punctuality' => $r->punctuality,
            'communication' => $r->communication,
            'overallExperience' => $r->overall_experience,
            'photoAttachmentIds' => $r->photo_attachment_ids,
            'careRating' => $r->care_rating,
            'careComment' => $r->care_comment,
            'verified' => $r->verified,
            'recordedById' => $r->recorded_by_id,
            'createdAt' => $r->created_at?->toIso8601ZuluString(),
            'updatedAt' => $r->updated_at?->toIso8601ZuluString(),
        ];
    }
}
