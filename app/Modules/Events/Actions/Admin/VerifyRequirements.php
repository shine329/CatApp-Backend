<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/events/{id}/verify-requirements` (mock `verifyRequirements`,
 * spec § 6.5): already verified → no-op; drafts and closed/cancelled events
 * → 409 (addition). Sets `requirements_verified_at`, closes the event-level
 * clarification, audit `event.requirements_verified`, customer-visible
 * activity, completes `verify:{eventId}` and opens `request-quotes:{srId}`
 * per active service request.
 */
final class VerifyRequirements
{
    public const NOT_OPEN = 'Only submitted, open events can be verified.';

    public function __construct(
        private readonly EventVisibility $visibility,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, User $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $event = $this->visibility->findOrFail($id, $actor, lock: true);
            if ($event->requirements_verified_at !== null) {
                return;
            }
            if ($event->is_draft || ! $event->isOpen()) {
                throw Errors::conflict(self::NOT_OPEN);
            }

            $event->requirements_verified_at = Carbon::now();
            $event->clarification_open = false;
            $event->save();

            Audit::record('event.requirements_verified', $event, entityLabel: $event->label());
            EventActivity::record($event->id, 'event', $event->id, 'Requirements verified with the customer', null, ActivityActor::staff($actor), internal: false);
            $this->tasks->complete("verify:{$event->id}");

            $srs = ServiceRequest::query()->where('event_id', $event->id)->whereNull('cancelled_at')->orderBy('sort_order')->get();
            $names = CatalogNames::services(array_values($srs->map(fn (ServiceRequest $sr): string => $sr->service_category_id)->all()));
            foreach ($srs as $sr) {
                $this->tasks->open(
                    "request-quotes:{$sr->id}",
                    'Request quotations: '.($names[$sr->service_category_id] ?? $sr->service_category_id),
                    $event->label(),
                    $event->id,
                    ['type' => 'service_request', 'id' => $sr->id, 'label' => $sr->reference],
                    $event->assigned_executive_id,
                );
            }

            $this->status->refresh($event);
        });
    }
}
