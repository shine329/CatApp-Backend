<?php

declare(strict_types=1);

namespace App\Modules\Events\Models;

use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Domain\TaskStatus;
use App\Shared\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A follow-up task (spec § 9.2). M1 creates and completes automatic tasks
 * only (`auto_key` set); the tasks API arrives in M4.
 *
 * @property string $id
 * @property string $title
 * @property string|null $description
 * @property string|null $event_id
 * @property string|null $related_type
 * @property string|null $related_id
 * @property string|null $related_label
 * @property string|null $assignee_id
 * @property TaskStatus $status
 * @property Priority $priority
 * @property Carbon $due_at
 * @property string|null $auto_key
 * @property string|null $created_by_id
 * @property Carbon|null $completed_at
 * @property string|null $completion_note
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Task extends Model
{
    use HasUlids;
    use HasVersion;

    protected $table = 'tasks';

    protected $guarded = ['id', 'version'];

    protected function casts(): array
    {
        return [
            'status' => TaskStatus::class,
            'priority' => Priority::class,
            'due_at' => 'datetime',
            'completed_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /**
     * Console `Task` (core/models/operations.ts). `history` is not stored in
     * M1; the creation and completion facts are rebuilt from the columns.
     *
     * @return array<string, mixed>
     */
    public function toConsole(): array
    {
        $history = [['at' => $this->created_at?->toIso8601ZuluString(), 'byName' => 'CatApp workflow', 'action' => 'Created automatically']];
        if ($this->completed_at !== null) {
            $history[] = [
                'at' => $this->completed_at->toIso8601ZuluString(),
                'byName' => 'CatApp workflow',
                'action' => $this->status === TaskStatus::Done ? 'Completed (workflow step done)' : 'Cancelled',
            ];
        }

        return array_filter([
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'assigneeId' => $this->assignee_id,
            'related' => $this->related_type !== null ? array_filter([
                'type' => $this->related_type,
                'id' => $this->related_id,
                'label' => $this->related_label,
            ], fn ($v) => $v !== null) : null,
            'eventId' => $this->event_id,
            'priority' => $this->priority->value,
            'dueAt' => $this->due_at->toIso8601ZuluString(),
            'status' => $this->status->value,
            'completionNotes' => $this->completion_note,
            'createdById' => $this->created_by_id ?? 'system',
            'createdAt' => $this->created_at?->toIso8601ZuluString(),
            'completedAt' => $this->completed_at?->toIso8601ZuluString(),
            'autoKey' => $this->auto_key,
            'recurrence' => 'none',
            'history' => $history,
        ], fn ($v) => $v !== null);
    }
}
