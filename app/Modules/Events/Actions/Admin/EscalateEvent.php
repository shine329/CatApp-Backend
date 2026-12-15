<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\PermissionHolders;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/events/{id}/escalate` (mock `escalateEvent`): any staff user
 * who can see the event. Reason required (422). Priority becomes urgent;
 * internal activity "Escalated"; audit `event.escalated`; `support_escalation`
 * to `events.assign` holders; task `escalation:{id}` for the first of them
 * (urgent, due in 4 hours).
 */
final class EscalateEvent
{
    public const REASON_REQUIRED = 'Explain why this event needs escalation.';

    public function __construct(
        private readonly EventVisibility $visibility,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, mixed $reason, User $actor): void
    {
        $reason = is_string($reason) ? trim($reason) : '';
        if ($reason === '') {
            throw Errors::invalid(['reason' => ['Required']], self::REASON_REQUIRED);
        }
        if (mb_strlen($reason) > 1000) {
            throw Errors::invalid(['reason' => ['Use at most 1000 characters']]);
        }

        DB::transaction(function () use ($id, $reason, $actor): void {
            $event = $this->visibility->findOrFail($id, $actor, lock: true);
            $event->priority = Priority::Urgent;
            $event->touch();

            EventActivity::record($event->id, 'event', $event->id, 'Escalated', $reason, ActivityActor::staff($actor));
            $audit = Audit::record('event.escalated', $event, reason: $reason, entityLabel: $event->label());

            $managers = PermissionHolders::activeInternalUserIds('events.assign');
            Outbox::toUsers(
                Outbox::SUPPORT_ESCALATION,
                $managers,
                "Escalation: {$event->label()}",
                $reason,
                "/app/events/{$event->id}",
                "escalation:{$event->id}:{$audit->id}",
                $actor,
                ['eventId' => $event->id],
            );
            $this->tasks->open(
                "escalation:{$event->id}",
                "Review escalation on {$event->label()}",
                $reason,
                $event->id,
                ['type' => 'event', 'id' => $event->id, 'label' => $event->label()],
                $managers[0] ?? null,
                Priority::Urgent,
                4,
            );

            $this->status->refresh($event);
        });
    }
}
