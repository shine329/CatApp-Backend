<?php

declare(strict_types=1);

namespace App\Modules\Partners\Support;

use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Notification intents of type `partner_registration` (spec § 9.3), recorded
 * in `outbox_events`; delivery is M4. The acting user is skipped, and a
 * dedupe key already recorded for a recipient is not recorded again.
 */
final class PartnerNotifications
{
    public const TYPE = 'partner_registration';

    /** @param list<string> $userIds */
    public static function send(array $userIds, string $title, string $body, string $link, string $dedupeKey, ?User $actor): void
    {
        $now = Carbon::now();
        foreach (array_unique($userIds) as $userId) {
            if ($actor !== null && $userId === $actor->id) {
                continue;
            }
            DB::table('outbox_events')->insertOrIgnore([
                'id' => (string) Str::ulid(),
                'type' => self::TYPE,
                'recipient_type' => 'user',
                'recipient_id' => $userId,
                'title' => $title,
                'body' => $body,
                'link' => $link,
                'dedupe_key' => $dedupeKey,
                'payload' => json_encode(['link' => $link], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'dispatched_at' => null,
            ]);
        }
    }
}
