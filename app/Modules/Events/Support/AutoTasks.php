<?php

declare(strict_types=1);

namespace App\Modules\Events\Support;

use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Models\Task;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Automatic workflow tasks (spec § 9.2, mock `autoTask` / `completeAutoTask`).
 * At most one open (`open|in_progress`) task per `auto_key`: opening one that
 * exists is a no-op (and a partial unique index guards concurrent opens).
 * Created by the system; default priority normal, due in 24 hours.
 *
 * Runs inside the caller's transaction; no endpoints until M4.
 */
final class AutoTasks
{
    /**
     * @param  array{type: string, id: string, label: string|null}|null  $related
     */
    public function open(
        string $autoKey,
        string $title,
        ?string $description = null,
        ?string $eventId = null,
        ?array $related = null,
        ?string $assigneeId = null,
        Priority $priority = Priority::Normal,
        int $dueInHours = 24,
    ): void {
        $exists = Task::query()->where('auto_key', $autoKey)->whereIn('status', TaskStatus::openValues())->exists();
        if ($exists) {
            return;
        }

        $now = Carbon::now();
        DB::table('tasks')->insertOrIgnore([
            'id' => (string) Str::ulid(),
            'title' => mb_substr($title, 0, 255),
            'description' => $description,
            'event_id' => $eventId,
            'related_type' => $related['type'] ?? null,
            'related_id' => $related['id'] ?? null,
            'related_label' => isset($related['label']) ? mb_substr($related['label'], 0, 64) : null,
            'assignee_id' => $assigneeId,
            'status' => TaskStatus::Open->value,
            'priority' => $priority->value,
            'due_at' => $now->copy()->addHours($dueInHours),
            'auto_key' => $autoKey,
            'created_by_id' => null,
            'version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** Completes the open task of a workflow step, if any. */
    public function complete(string $autoKey, ?string $note = null): void
    {
        $this->close(
            Task::query()->where('auto_key', $autoKey),
            TaskStatus::Done,
            $note ?? 'Completed by workflow',
        );
    }

    /** Reassignment: the previous executive's open automatic tasks of the event move to the new one. */
    public function moveOpen(string $eventId, ?string $fromUserId, string $toUserId): void
    {
        Task::query()
            ->where('event_id', $eventId)
            ->whereNotNull('auto_key')
            ->whereIn('status', TaskStatus::openValues())
            ->when($fromUserId === null, fn ($q) => $q->whereNull('assignee_id'), fn ($q) => $q->where('assignee_id', $fromUserId))
            ->update(['assignee_id' => $toUserId, 'version' => DB::raw('version + 1'), 'updated_at' => Carbon::now()]);
    }

    /** Cancelling an event cancels all its open tasks. */
    public function cancelForEvent(string $eventId): void
    {
        $this->close(Task::query()->where('event_id', $eventId), TaskStatus::Cancelled, null);
    }

    /** Cancelling a service request cancels the open tasks related to it. */
    public function cancelForRelated(string $type, string $id): void
    {
        $this->close(Task::query()->where('related_type', $type)->where('related_id', $id), TaskStatus::Cancelled, null);
    }

    /** @param Builder<Task> $query */
    private function close(Builder $query, TaskStatus $status, ?string $note): void
    {
        $now = Carbon::now();
        $query->whereIn('status', TaskStatus::openValues())->update([
            'status' => $status->value,
            'completed_at' => $now,
            'completion_note' => $note,
            'version' => DB::raw('version + 1'),
            'updated_at' => $now,
        ]);
    }
}
