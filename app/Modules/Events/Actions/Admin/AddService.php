<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Events\Actions\Support\ChangedBy;
use App\Modules\Events\Actions\Support\ServiceRequests;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/events/{eventId}/services` (mock `addService`): the service
 * must exist and be active (422); an active request for it already on the
 * event → 409 "{Service} is already part of this event."; closed/cancelled
 * events → 409 (addition). Creates the request with revision 1; audit
 * `service_request.added`; customer-visible activity; on a verified event,
 * task `request-quotes:{srId}`.
 */
final class AddService
{
    public function __construct(
        private readonly EventVisibility $visibility,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $eventId, mixed $serviceCategoryId, mixed $answers, mixed $notes, User $actor): ServiceRequest
    {
        $service = is_string($serviceCategoryId) && $serviceCategoryId !== ''
            ? ServiceCategory::query()->whereKey($serviceCategoryId)->where('active', true)->first()
            : null;
        if ($service === null) {
            throw Errors::invalid(['serviceCategoryId' => ['Choose an available service']]);
        }
        $answers ??= [];
        if (! is_array($answers) || ($answers !== [] && array_is_list($answers)) || count($answers) > 200) {
            throw Errors::invalid(['answers' => ['Send the answers as an object keyed by field id']]);
        }
        $notes = is_string($notes) ? trim($notes) : '';
        if (mb_strlen($notes) > 2000) {
            throw Errors::invalid(['notes' => ['Use at most 2000 characters']]);
        }
        /** @var array<string, mixed> $answers */

        return DB::transaction(function () use ($eventId, $service, $answers, $notes, $actor): ServiceRequest {
            $event = $this->visibility->findOrFail($eventId, $actor, lock: true);
            if (! $event->isOpen()) {
                throw Errors::conflict(UpdateEvent::CLOSED);
            }
            $exists = ServiceRequest::query()->where('event_id', $event->id)->where('service_category_id', $service->id)->whereNull('cancelled_at')->exists();
            if ($exists) {
                throw Errors::conflict("{$service->name} is already part of this event.");
            }

            $sr = ServiceRequests::create($event, $service, $answers, $notes, ChangedBy::staff($actor));
            $event->touch();

            Audit::record('service_request.added', $sr, after: ['service' => $service->name], entityLabel: $sr->reference);
            EventActivity::record($event->id, 'service_request', $sr->id, "Service added: {$service->name}", null, ActivityActor::staff($actor), internal: false);
            if ($event->requirements_verified_at !== null) {
                $this->tasks->open(
                    "request-quotes:{$sr->id}",
                    "Request quotations: {$service->name}",
                    $event->label(),
                    $event->id,
                    ['type' => 'service_request', 'id' => $sr->id, 'label' => $sr->reference],
                    $event->assigned_executive_id,
                );
            }

            $this->status->refresh($event);

            return $sr->refresh();
        });
    }
}
