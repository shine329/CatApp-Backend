<?php

declare(strict_types=1);

namespace App\Modules\Events\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Push\CustomerPush;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records notification intents in `outbox_events` (spec § 9.3, decision 3),
 * inside the caller's transaction. Customer rows are the app's notification
 * list and, once Firebase is set up, phone alerts (`CustomerPush`); staff
 * delivery is still to come. The acting user is skipped, and a dedupe key already recorded for a
 * recipient is not recorded again (mock `notify`).
 */
final class Outbox
{
    // Staff notification types (console `NotificationType`, decision 16).
    public const EVENT_REQUEST = 'event_request';

    public const ASSIGNMENT = 'assignment';

    public const SUPPORT_ESCALATION = 'support_escalation';

    public const QUOTATION_REQUEST = 'quotation_request';

    public const EVENT_ALTERNATIVE_DATES = 'event_alternative_dates';

    public const EVENT_CANCELLATION_REQUESTED = 'event_cancellation_requested';

    // Customer notification types (design § 9.3; texts are final in M4).
    public const CUSTOMER_CARE_ASSIGNED = 'careAssigned';

    public const CUSTOMER_CLARIFICATION_REQUESTED = 'clarificationRequested';

    public const CUSTOMER_SUPPORT_UPDATE = 'supportUpdate';

    /**
     * @param  iterable<string>  $userIds
     * @param  array<string, mixed>  $payload
     */
    public static function toUsers(string $type, iterable $userIds, string $title, string $body, ?string $link, string $dedupeKey, ?User $actor, array $payload = []): void
    {
        $seen = [];
        foreach ($userIds as $userId) {
            if (isset($seen[$userId]) || ($actor !== null && $actor->id === $userId)) {
                continue;
            }
            $seen[$userId] = true;
            self::insert($type, 'user', $userId, $title, $body, $link, $dedupeKey, $payload);
        }
    }

    /** @param array<string, mixed> $payload */
    public static function toCustomer(string $type, string $customerId, string $title, string $body, ?string $link, string $dedupeKey, array $payload = []): void
    {
        $id = self::insert($type, 'customer', $customerId, $title, $body, $link, $dedupeKey, $payload);
        if ($id !== null) {
            CustomerPush::queue($id);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return string|null the new row, null when it was already recorded
     */
    private static function insert(string $type, string $recipientType, string $recipientId, string $title, string $body, ?string $link, string $dedupeKey, array $payload): ?string
    {
        $id = (string) Str::ulid();
        $inserted = DB::table('outbox_events')->insertOrIgnore([
            'id' => $id,
            'type' => $type,
            'recipient_type' => $recipientType,
            'recipient_id' => $recipientId,
            'title' => mb_substr($title, 0, 255),
            'body' => $body,
            'link' => $link,
            'dedupe_key' => mb_substr($dedupeKey, 0, 191),
            'payload' => json_encode($payload + ($link !== null ? ['link' => $link] : []) ?: new \stdClass, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at' => Carbon::now(),
            'dispatched_at' => null,
        ]);

        return $inserted === 1 ? $id : null;
    }
}
