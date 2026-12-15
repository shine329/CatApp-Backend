<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /admin/events/{id}/clarification` (mock `setClarification`, spec
 * § 6.5): opens or resolves a clarification on the event or one of its
 * service requests. Customer-visible activity, audit
 * `event.clarification_opened|resolved` (reason = message). Opening needs a
 * message (422, addition), creates `clarify:{srId ?? eventId}` and records a
 * `clarificationRequested` customer notification; resolving completes the task.
 */
final class SetClarification
{
    public function __construct(
        private readonly EventVisibility $visibility,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, mixed $serviceRequestId, mixed $open, mixed $message, User $actor): void
    {
        if (! is_bool($open)) {
            throw Errors::invalid(['open' => ['Choose true or false']]);
        }
        $message = is_string($message) ? trim($message) : '';
        if ($open && $message === '') {
            throw Errors::invalid(['message' => ['Tell the customer what needs clarifying.']], 'Tell the customer what needs clarifying.');
        }
        if (mb_strlen($message) > 2000) {
            throw Errors::invalid(['message' => ['Use at most 2000 characters']]);
        }
        $srId = is_string($serviceRequestId) && $serviceRequestId !== '' ? $serviceRequestId : null;

        DB::transaction(function () use ($id, $srId, $open, $message, $actor): void {
            $event = $this->visibility->findOrFail($id, $actor, lock: true);
            if (! $event->isOpen()) {
                throw Errors::conflict(UpdateEvent::CLOSED);
            }

            $label = 'event details';
            if ($srId !== null) {
                $sr = ServiceRequest::query()->whereKey($srId)->where('event_id', $event->id)->first();
                if ($sr === null) {
                    throw new HttpException(404, ServiceRequest::NOT_FOUND);
                }
                $sr->clarification_open = $open;
                $sr->save();
                $label = CatalogNames::service($sr->service_category_id);
            } else {
                $event->clarification_open = $open;
            }
            $event->touch();

            $title = $open ? "Clarification requested ({$label})" : "Clarification resolved ({$label})";
            EventActivity::record($event->id, 'event', $event->id, $title, $message !== '' ? $message : null, ActivityActor::staff($actor), internal: false);
            $audit = Audit::record($open ? 'event.clarification_opened' : 'event.clarification_resolved', $event, reason: $message !== '' ? $message : null, entityLabel: $event->label());

            $key = 'clarify:'.($srId ?? $event->id);
            if ($open) {
                $this->tasks->open(
                    $key,
                    "Get clarification from customer ({$label})",
                    $message,
                    $event->id,
                    ['type' => 'event', 'id' => $event->id, 'label' => $event->label()],
                    $event->assigned_executive_id,
                    Priority::High,
                    24,
                );
                Outbox::toCustomer(
                    Outbox::CUSTOMER_CLARIFICATION_REQUESTED,
                    $event->customer_id,
                    'CatApp needs a detail from you',
                    $message,
                    "/events/{$event->id}",
                    "clarification:{$key}:{$audit->id}",
                    ['eventId' => $event->id, 'serviceRequestId' => $srId],
                );
            } else {
                $this->tasks->complete($key);
            }

            $this->status->refresh($event);
        });
    }
}
