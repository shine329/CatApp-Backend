<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Support;

use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\RequirementRevision;
use App\Modules\Events\Models\ServiceRequest;
use Illuminate\Support\Carbon;

/**
 * Service request writes shared by the staff and app paths (mock
 * `createServiceRequest`, `bumpRequirementRevision`). Must run inside the
 * caller's transaction.
 */
final class ServiceRequests
{
    /**
     * Creates a service request answered against the latest published form
     * version (1 when none, mock `schema?.version ?? 1`), with revision 1
     * (not material). Gets a reference `{eventRef}-S{n}` when the event has one.
     *
     * @param  array<string, mixed>  $answers
     */
    public static function create(Event $event, ServiceCategory $service, array $answers, string $notes, ChangedBy $by, ?int $sortOrder = null): ServiceRequest
    {
        $schema = FormSchema::latestPublished($service->form_schema_key);

        $sr = new ServiceRequest;
        $sr->event_id = $event->id;
        $sr->service_category_id = $service->id;
        $sr->form_schema_key = $service->form_schema_key;
        $sr->schema_version = $schema->version ?? 1;
        $sr->answers = $answers;
        $sr->notes = $notes;
        $sr->sort_order = $sortOrder ?? ((int) ServiceRequest::query()->where('event_id', $event->id)->max('sort_order')) + 1;
        $sr->reference = $event->reference !== null ? self::nextReference($event) : null;
        $sr->save();

        self::appendRevision($sr, $answers, $notes, $by, null, false);

        return $sr;
    }

    /** `{eventReference}-S{n}`, n = service requests of the event that already have a reference (cancelled included) + 1. */
    public static function nextReference(Event $event): string
    {
        $n = ServiceRequest::query()->where('event_id', $event->id)->whereNotNull('reference')->count() + 1;

        return "{$event->reference}-S{$n}";
    }

    /** @param array<string, mixed> $answers */
    public static function appendRevision(ServiceRequest $sr, array $answers, string $notes, ChangedBy $by, ?string $reason, bool $material): RequirementRevision
    {
        $last = (int) RequirementRevision::query()->where('service_request_id', $sr->id)->max('version');

        $rev = new RequirementRevision;
        $rev->service_request_id = $sr->id;
        $rev->version = $last + 1;
        $rev->answers = $answers;
        $rev->notes = $notes;
        $rev->schema_version = $sr->schema_version;
        $rev->changed_by_type = $by->type;
        $rev->changed_by_id = $by->id;
        $rev->changed_by_name = mb_substr($by->name, 0, 160);
        $rev->reason = $reason;
        $rev->material = $material;
        $rev->created_at = Carbon::now();
        $rev->save();

        return $rev;
    }
}
