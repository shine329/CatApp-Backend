<?php

declare(strict_types=1);

namespace App\Modules\Events\Http\Admin;

use App\Modules\Catalog\Http\Admin\FormSchemaResource;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Events\Models\RequirementRevision;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\JsonObject;
use App\Modules\Files\Http\AttachmentResource;
use App\Modules\Files\Models\Attachment;
use App\Modules\Quotations\Support\QuotationSummaries;
use App\Modules\Sourcing\Support\InvitationViews;
use Illuminate\Support\Facades\DB;

/**
 * Console `ServiceRequestView` (spec § 6.5): the service request with its
 * revisions and attachments, plus `status`, `categoryName`, the schema
 * version it was answered against, `invitations` (`InvitationView[]`),
 * `quotationCount` (quotations with a submitted version, M2 spec § 7.6) and
 * `version`.
 */
final class ServiceRequestPresenter
{
    /**
     * @param  iterable<ServiceRequest>  $serviceRequests
     * @return list<array<string, mixed>>
     */
    public static function views(iterable $serviceRequests): array
    {
        $list = [];
        foreach ($serviceRequests as $sr) {
            $list[] = $sr;
        }
        if ($list === []) {
            return [];
        }

        $ids = array_map(fn (ServiceRequest $s): string => $s->id, $list);
        $names = CatalogNames::services(array_map(fn (ServiceRequest $s): string => $s->service_category_id, $list));

        $revisions = RequirementRevision::query()->whereIn('service_request_id', $ids)->orderBy('version')->get()->groupBy('service_request_id');

        $links = DB::table('service_request_attachments')->whereIn('service_request_id', $ids)->orderBy('created_at')->get();
        $attachments = Attachment::query()->whereIn('id', $links->pluck('attachment_id')->all())->get()->keyBy('id');
        $attachmentsBySr = [];
        foreach ($links as $l) {
            $a = $attachments->get((string) $l->attachment_id);
            if ($a !== null) {
                $attachmentsBySr[(string) $l->service_request_id][] = (new AttachmentResource($a, 'admin'))->resolve();
            }
        }

        $schemas = [];
        $keys = array_values(array_unique(array_map(fn (ServiceRequest $s): string => $s->form_schema_key, $list)));
        foreach (FormSchema::query()->whereIn('schema_key', $keys)->get() as $schema) {
            $schemas[$schema->schema_key.'@'.$schema->version] = $schema;
        }

        $invitations = InvitationViews::forServiceRequests($ids);
        $quotationCounts = [];
        foreach (array_unique(array_map(fn (ServiceRequest $s): string => $s->event_id, $list)) as $eventId) {
            $quotationCounts += QuotationSummaries::countsByServiceRequest($eventId);
        }

        $out = [];
        foreach ($list as $sr) {
            $schema = $schemas[$sr->form_schema_key.'@'.$sr->schema_version] ?? null;
            $out[] = array_filter([
                'id' => $sr->id,
                'reference' => $sr->reference ?? '',
                'eventId' => $sr->event_id,
                'serviceCategoryId' => $sr->service_category_id,
                'answers' => JsonObject::out($sr->answers),
                'notes' => $sr->notes,
                'schemaVersion' => $sr->schema_version,
                'revisions' => array_values(($revisions->get($sr->id) ?? collect())->map(fn (RequirementRevision $r): array => self::revision($r))->all()),
                'attachments' => $attachmentsBySr[$sr->id] ?? [],
                'clarificationOpen' => $sr->clarification_open,
                'quotationDeadline' => $sr->quotation_deadline?->toIso8601ZuluString(),
                'preferredPartnerId' => $sr->preferred_partner_id,
                'cancelledAt' => $sr->cancelled_at?->toIso8601ZuluString(),
                'cancellationReason' => $sr->cancellation_reason,
                'createdAt' => $sr->created_at?->toIso8601ZuluString(),
                'status' => $sr->status_internal->value,
                'categoryName' => $names[$sr->service_category_id] ?? $sr->service_category_id,
                'schema' => $schema !== null ? (new FormSchemaResource($schema))->resolve() : null,
                'invitations' => $invitations[$sr->id] ?? [],
                'quotationCount' => $quotationCounts[$sr->id] ?? 0,
                'version' => $sr->version,
            ], fn ($v) => $v !== null);
        }

        return $out;
    }

    /** @return array<string, mixed> console `RequirementRevision` */
    public static function revision(RequirementRevision $r): array
    {
        return array_filter([
            'version' => $r->version,
            'answers' => JsonObject::out($r->answers),
            'notes' => $r->notes,
            'schemaVersion' => $r->schema_version,
            'changedById' => $r->changed_by_id ?? $r->changed_by_type,
            'changedByName' => $r->changed_by_name,
            'at' => $r->created_at?->toIso8601ZuluString(),
            'reason' => $r->reason,
            'material' => $r->material,
        ], fn ($v) => $v !== null);
    }
}
