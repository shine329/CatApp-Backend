<?php

declare(strict_types=1);

namespace App\Modules\Partners\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Partner entries of the activity feed (`activity_entries`, spec § 6.1):
 * console `entityType: 'partner'`, `entityId` = partner id, no event.
 * Partner activity is always internal (staff-only).
 */
final class PartnerActivity
{
    public const SUBJECT_TYPE = 'partner';

    public static function record(ServicePartner $partner, string $title, ?string $detail, ?User $actor): void
    {
        DB::table('activity_entries')->insert([
            'id' => (string) Str::ulid(),
            'event_id' => null,
            'subject_type' => self::SUBJECT_TYPE,
            'subject_id' => $partner->id,
            'title' => mb_substr($title, 0, 255),
            'detail' => $detail,
            'actor_kind' => PartnerActors::kind($actor),
            'actor_id' => $actor?->id,
            'actor_name' => PartnerActors::name($actor, $partner),
            'internal' => true,
            'created_at' => Carbon::now(),
        ]);
    }

    /**
     * Console `ActivityEntry[]` for the partner, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function forPartner(ServicePartner $partner, int $limit = 100): array
    {
        return array_values(DB::table('activity_entries')
            ->where('subject_type', self::SUBJECT_TYPE)
            ->where('subject_id', $partner->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (object $row): array => array_filter([
                'id' => (string) $row->id,
                'eventId' => $row->event_id !== null ? (string) $row->event_id : null,
                'entityType' => (string) $row->subject_type,
                'entityId' => (string) $row->subject_id,
                'title' => (string) $row->title,
                'detail' => $row->detail !== null ? (string) $row->detail : null,
                'actorName' => (string) $row->actor_name,
                'actorKind' => (string) $row->actor_kind,
                'at' => Carbon::parse((string) $row->created_at)->toIso8601ZuluString(),
                'internal' => (bool) $row->internal,
            ], fn ($v) => $v !== null))
            ->all());
    }
}
