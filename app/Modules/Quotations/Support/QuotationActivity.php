<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Internal activity entries of the Quotations module (spec § 7.2). Staff and
 * system entries go through `EventActivity`; partner entries carry the
 * partner's business name as the actor (spec § 1.7), which `ActivityActor`
 * cannot express, so they are written here the same way.
 */
final class QuotationActivity
{
    public static function staff(string $eventId, string $subjectType, string $subjectId, string $title, ?string $detail, User $actor): void
    {
        EventActivity::record($eventId, $subjectType, $subjectId, $title, $detail, ActivityActor::staff($actor));
    }

    public static function system(string $eventId, string $subjectType, string $subjectId, string $title, ?string $detail): void
    {
        EventActivity::record($eventId, $subjectType, $subjectId, $title, $detail, ActivityActor::system());
    }

    public static function partner(string $eventId, string $subjectType, string $subjectId, string $title, ?string $detail, User $actor, ServicePartner $partner): void
    {
        $now = Carbon::now();

        $entry = new ActivityEntry;
        $entry->event_id = $eventId;
        $entry->subject_type = $subjectType;
        $entry->subject_id = $subjectId;
        $entry->title = mb_substr($title, 0, 255);
        $entry->detail = $detail;
        $entry->actor_kind = 'partner';
        $entry->actor_id = $actor->id;
        $entry->actor_name = mb_substr($partner->business_name, 0, 160);
        $entry->internal = true;
        $entry->created_at = $now;
        $entry->save();

        DB::table('events')->where('id', $eventId)->update(['last_activity_at' => $now, 'updated_at' => $now]);
    }
}
