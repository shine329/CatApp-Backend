<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Comms\Models\Conversation;
use App\Modules\Customers\Actions\AssignCustomer;
use App\Modules\Customers\Support\StaffDirectory;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/events/assign` (mock `assignEvents`, spec § 6.5). The
 * executive must be an active internal user (422). Every event is
 * access-checked (404) and must be open (409, decision 14); one already
 * assigned to this executive is skipped. Per event:
 *
 *   1. set the executive; audit `event.assigned`;
 *   2. internal activity "Assigned to {name}";
 *   3. `assignment` notification to the executive;
 *   4. complete `assign:{eventId}`; 5. move the previous assignee's open automatic tasks;
 *   6. not verified → `verify:{eventId}` (high, 24 h);
 *   7. the customer's executive, if empty (`AssignCustomer::assignIfEmpty`);
 *   8. customer notification `careAssigned`; 9. recompute (`unassigned` → `underReview`).
 *
 * The whole batch is one transaction.
 */
final class AssignEvents
{
    public const CLOSED = 'Closed or cancelled events cannot be reassigned.';

    public function __construct(
        private readonly EventVisibility $visibility,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(mixed $eventIds, mixed $executiveId, User $actor): void
    {
        if (! is_array($eventIds) || ! array_is_list($eventIds) || $eventIds === [] || count($eventIds) > 100) {
            throw Errors::invalid(['eventIds' => ['Choose between 1 and 100 events.']]);
        }
        foreach ($eventIds as $id) {
            if (! is_string($id) || $id === '') {
                throw Errors::invalid(['eventIds' => ['Choose between 1 and 100 events.']]);
            }
        }
        $executive = StaffDirectory::requireActiveInternal($executiveId, 'executiveId');

        DB::transaction(function () use ($eventIds, $executive, $actor): void {
            foreach (array_values(array_unique($eventIds)) as $id) {
                $event = $this->visibility->findOrFail($id, $actor, lock: true);
                $this->assign($event, $executive, $actor);
            }
        });
    }

    /**
     * The per-event workflow, without the permission check (also run by
     * "create on behalf" and "submit draft"). Caller holds the transaction.
     */
    public function assign(Event $event, User $executive, User $actor): void
    {
        if (! $event->isOpen()) {
            throw Errors::conflict(self::CLOSED);
        }
        if ($event->assigned_executive_id === $executive->id) {
            return;
        }

        $event->load('customer');
        $previous = $event->assigned_executive_id !== null ? User::query()->find($event->assigned_executive_id) : null;
        $previousId = $event->assigned_executive_id;

        $event->assigned_executive_id = $executive->id;
        $event->save();
        // The customer's conversation about this event follows its executive.
        Conversation::query()->where('event_id', $event->id)->where('channel', Conversation::CUSTOMER)->update(['assignee_id' => null]);

        $audit = Audit::record(
            'event.assigned',
            $event,
            before: ['executive' => $previous->name ?? '—'],
            after: ['executive' => $executive->name],
            entityLabel: $event->label(),
        );
        EventActivity::record($event->id, 'event', $event->id, "Assigned to {$executive->name}", $previous !== null ? "Previously {$previous->name}" : null, ActivityActor::staff($actor));

        $ref = $event->label();
        Outbox::toUsers(
            Outbox::ASSIGNMENT,
            [$executive->id],
            "You were assigned {$ref}",
            $event->name,
            "/app/events/{$event->id}",
            "assignment:{$event->id}:{$executive->id}:{$audit->id}",
            $actor,
            ['eventId' => $event->id],
        );

        $this->tasks->complete("assign:{$event->id}", "Assigned to {$executive->name}");
        $this->tasks->moveOpen($event->id, $previousId, $executive->id);
        if ($event->requirements_verified_at === null) {
            $this->tasks->open(
                "verify:{$event->id}",
                'Verify requirements with the customer',
                "{$ref} · {$event->name}",
                $event->id,
                ['type' => 'event', 'id' => $event->id, 'label' => $ref],
                $executive->id,
                Priority::High,
                24,
            );
        }

        AssignCustomer::assignIfEmpty($event->customer, $executive);

        if (! $event->is_draft) {
            Outbox::toCustomer(
                Outbox::CUSTOMER_CARE_ASSIGNED,
                $event->customer_id,
                'Your CatApp care executive',
                "{$executive->name} will help you plan {$event->name}.",
                "/events/{$event->id}",
                "careAssigned:{$event->id}:{$executive->id}",
                ['eventId' => $event->id, 'executiveName' => $executive->name],
            );
        }

        $this->status->refresh($event);
    }
}
