<?php

declare(strict_types=1);

namespace App\Modules\Events\Support;

use App\Modules\Events\Models\ActivityEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Writes activity entries (spec § 6.1, mock `activity`). Internal (staff-only)
 * by default. An entry with an event touches `events.last_activity_at` and
 * `updated_at` without bumping the event's `version` (mock `touchEvent`).
 */
final class EventActivity
{
    public static function record(
        ?string $eventId,
        string $subjectType,
        string $subjectId,
        string $title,
        ?string $detail,
        ActivityActor $actor,
        bool $internal = true,
    ): ActivityEntry {
        $now = Carbon::now();

        $entry = new ActivityEntry;
        $entry->event_id = $eventId;
        $entry->subject_type = $subjectType;
        $entry->subject_id = $subjectId;
        $entry->title = mb_substr($title, 0, 255);
        $entry->detail = $detail;
        $entry->actor_kind = $actor->kind;
        $entry->actor_id = $actor->id;
        $entry->actor_name = mb_substr($actor->name, 0, 160);
        $entry->internal = $internal;
        $entry->created_at = $now;
        $entry->save();

        if ($eventId !== null) {
            DB::table('events')->where('id', $eventId)->update(['last_activity_at' => $now, 'updated_at' => $now]);
        }

        return $entry;
    }
}
