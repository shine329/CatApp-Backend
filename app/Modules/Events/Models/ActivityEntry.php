<?php

declare(strict_types=1);

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * An activity feed entry (spec § 6.1). Written through `EventActivity` (or the
 * Partners / Customers recorders); append-only.
 *
 * @property string $id
 * @property string|null $event_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $title
 * @property string|null $detail
 * @property string $actor_kind
 * @property string|null $actor_id
 * @property string $actor_name
 * @property bool $internal
 * @property Carbon $created_at
 */
class ActivityEntry extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'activity_entries';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['internal' => 'boolean', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Activity entries are append-only.');
        });
        static::deleting(function (): void {
            throw new LogicException('Activity entries are append-only.');
        });
    }

    /**
     * Console `ActivityEntry`.
     *
     * @return array<string, mixed>
     */
    public function toConsole(): array
    {
        return array_filter([
            'id' => $this->id,
            'eventId' => $this->event_id,
            'entityType' => $this->subject_type,
            'entityId' => $this->subject_id,
            'title' => $this->title,
            'detail' => $this->detail,
            'actorName' => $this->actor_name,
            'actorKind' => $this->actor_kind,
            'at' => $this->created_at->toIso8601ZuluString(),
            'internal' => $this->internal,
        ], fn ($v) => $v !== null);
    }
}
