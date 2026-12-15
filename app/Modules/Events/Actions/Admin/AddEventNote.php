<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/events/{id}/notes` (mock `addEventNote`): access, then
 * `events.edit` or being the assigned executive (403), non-blank text (422);
 * an internal activity entry with entity `note`.
 */
final class AddEventNote
{
    public const FORBIDDEN = 'You do not have permission to add notes to this event.';

    public const MAX_LENGTH = 5000;

    public function __construct(private readonly EventVisibility $visibility) {}

    public function __invoke(string $id, mixed $text, User $actor): void
    {
        $event = $this->visibility->findOrFail($id, $actor);
        if (! $actor->hasAnyPermission('events.edit') && $event->assigned_executive_id !== $actor->id) {
            throw Errors::make(403, self::FORBIDDEN);
        }
        $text = is_string($text) ? trim($text) : '';
        if ($text === '') {
            throw Errors::invalid(['text' => ['Note cannot be empty.']], 'Note cannot be empty.');
        }
        if (mb_strlen($text) > self::MAX_LENGTH) {
            throw Errors::invalid(['text' => ['Use at most '.self::MAX_LENGTH.' characters.']]);
        }

        DB::transaction(function () use ($event, $text, $actor): void {
            EventActivity::record($event->id, 'note', $event->id, 'Internal note', $text, ActivityActor::staff($actor));
        });
    }
}
