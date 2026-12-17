<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Catalog\Http\Admin\FormSchemaResource;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\JsonObject;
use App\Modules\Files\Http\AttachmentResource;
use App\Modules\Files\Models\Attachment;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Modules\Sourcing\Models\QuotationRequestFollowUp;
use Illuminate\Support\Facades\DB;

/**
 * The partner's `PartnerRequestView` (spec § 4.3, mock `partnerRequestView`):
 * an allow-list that never carries the customer's name or contact details,
 * the venue name or address, the budget or internal notes. The event
 * location is reduced to its last comma-separated part.
 */
final class PartnerRequestViews
{
    /** @return array<string, mixed> */
    public static function one(QuotationRequest $inv): array
    {
        return self::many([$inv])[0];
    }

    /** The latest requirement revision of a service request (1 when there is none). */
    public static function latestRevision(string $serviceRequestId): int
    {
        return max(1, (int) DB::table('requirement_revisions')->where('service_request_id', $serviceRequestId)->max('version'));
    }

    /**
     * @param  iterable<QuotationRequest>  $invitations
     * @return list<array<string, mixed>>
     */
    public static function many(iterable $invitations): array
    {
        $list = [];
        foreach ($invitations as $i) {
            $list[] = $i;
        }
        if ($list === []) {
            return [];
        }

        $invIds = array_map(fn (QuotationRequest $i): string => $i->id, $list);
        $srIds = array_values(array_unique(array_map(fn (QuotationRequest $i): string => $i->service_request_id, $list)));
        $eventIds = array_values(array_unique(array_map(fn (QuotationRequest $i): string => $i->event_id, $list)));

        $srs = ServiceRequest::query()->whereIn('id', $srIds)->get()->keyBy('id');
        $events = Event::query()->whereIn('id', $eventIds)->get()->keyBy('id');
        $services = CatalogNames::services(array_values($srs->map(fn (ServiceRequest $s): string => $s->service_category_id)->all()));
        $eventCategories = CatalogNames::eventCategories(array_values(array_filter($events->map(fn (Event $e): ?string => $e->category_id)->all())));

        /** @var array<string, int> $revisions */
        $revisions = DB::table('requirement_revisions')
            ->whereIn('service_request_id', $srIds)
            ->groupBy('service_request_id')
            ->selectRaw('service_request_id, max(version) as v')
            ->pluck('v', 'service_request_id')
            ->map(fn ($v): int => (int) $v)
            ->all();

        $followUps = QuotationRequestFollowUp::query()->whereIn('quotation_request_id', $invIds)->orderBy('created_at')->get()->groupBy('quotation_request_id');
        $quotations = Quotation::query()->with('versions')->whereIn('quotation_request_id', $invIds)->orderBy('created_at')->orderBy('id')->get()->groupBy('quotation_request_id');

        $links = DB::table('service_request_attachments')->whereIn('service_request_id', $srIds)->orderBy('created_at')->get();
        $attachments = Attachment::query()->whereIn('id', $links->pluck('attachment_id')->all())->where('visibility', '!=', 'internal')->get()->keyBy('id');
        $attachmentsBySr = [];
        foreach ($links as $l) {
            $a = $attachments->get((string) $l->attachment_id);
            if ($a !== null) {
                $attachmentsBySr[(string) $l->service_request_id][] = (new AttachmentResource($a, 'partner'))->resolve();
            }
        }

        $schemas = [];
        $keys = array_values(array_unique(array_values($srs->map(fn (ServiceRequest $s): string => $s->form_schema_key)->all())));
        foreach (FormSchema::query()->whereIn('schema_key', $keys)->get() as $schema) {
            $schemas[$schema->schema_key.'@'.$schema->version] = $schema;
        }

        $out = [];
        foreach ($list as $inv) {
            /** @var ServiceRequest $sr */
            $sr = $srs->get($inv->service_request_id);
            /** @var Event $e */
            $e = $events->get($inv->event_id);
            $latestRev = max(1, $revisions[$sr->id] ?? 1);
            $schema = $schemas[$sr->form_schema_key.'@'.$sr->schema_version] ?? null;

            $qs = array_values(($quotations->get($inv->id) ?? collect())->all());
            $main = null;
            foreach ($qs as $q) {
                if ($q->alternative_of === null) {
                    $main = $q;
                    break;
                }
            }
            $main ??= $qs[0] ?? null;

            $out[] = array_filter([
                'invitation' => self::invitation($inv, array_values(($followUps->get($inv->id) ?? collect())->all())),
                'event' => array_filter([
                    'reference' => $e->reference ?? '',
                    'categoryName' => $e->category_id !== null ? ($eventCategories[$e->category_id] ?? '') : ($e->custom_category_name ?? ''),
                    'date' => $e->dateString(),
                    'startTime' => $e->start_time,
                    'approximateLocation' => self::approximateLocation($e->location),
                    'guestCount' => $e->guest_count,
                    'setting' => $e->setting->value,
                ], fn ($x) => $x !== null),
                'service' => array_filter([
                    'id' => $sr->id,
                    'reference' => $sr->reference ?? '',
                    'serviceCategoryId' => $sr->service_category_id,
                    'name' => $services[$sr->service_category_id] ?? $sr->service_category_id,
                    'answers' => JsonObject::out($sr->answers),
                    'notes' => $sr->notes,
                    'schema' => $schema !== null ? (new FormSchemaResource($schema))->resolve() : null,
                    'attachments' => $attachmentsBySr[$sr->id] ?? [],
                    'requirementVersion' => $latestRev,
                ], fn ($x) => $x !== null),
                'requirementsChanged' => $inv->requirement_version_seen < $latestRev,
                'quotation' => $main !== null ? QuotationPresenter::partner($main) : null,
                'alternatives' => array_values(array_map(
                    fn (Quotation $q): array => ['id' => $q->id, 'reference' => $q->reference, 'status' => $q->status->value],
                    array_filter($qs, fn (Quotation $q): bool => $q !== $main),
                )),
            ], fn ($x) => $x !== null);
        }

        return $out;
    }

    /** Mock `approximateLocation`: the last comma-separated part, trimmed. */
    public static function approximateLocation(string $location): string
    {
        $parts = explode(',', $location);

        return trim((string) end($parts));
    }

    /**
     * Console `PartnerQuotationRequest`: `InvitationView` without the partner
     * name/city, quotation link and `requirementsChanged`.
     *
     * @param  list<QuotationRequestFollowUp>  $followUps
     * @return array<string, mixed>
     */
    private static function invitation(QuotationRequest $inv, array $followUps): array
    {
        return array_filter([
            'id' => $inv->id,
            'serviceRequestId' => $inv->service_request_id,
            'eventId' => $inv->event_id,
            'partnerId' => $inv->partner_id,
            'status' => $inv->status->value,
            'sentAt' => $inv->sent_at->toIso8601ZuluString(),
            'sentById' => $inv->sent_by_id,
            'viewedAt' => $inv->viewed_at?->toIso8601ZuluString(),
            'respondedAt' => $inv->responded_at?->toIso8601ZuluString(),
            'deadline' => $inv->deadline?->toIso8601ZuluString(),
            'declineReason' => $inv->decline_reason,
            'clarificationQuestion' => $inv->clarification_question,
            'clarificationAnswer' => $inv->clarification_answer,
            'requirementVersionSeen' => $inv->requirement_version_seen,
            'matchedBy' => $inv->matched_by,
            'followUps' => array_map(fn (QuotationRequestFollowUp $f): array => array_filter([
                'at' => $f->created_at->toIso8601ZuluString(),
                'byId' => $f->by_id,
                'note' => $f->note,
            ], fn ($x) => $x !== null), $followUps),
            'version' => $inv->version,
        ], fn ($x) => $x !== null);
    }
}
