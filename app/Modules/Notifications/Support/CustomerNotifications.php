<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * How a customer `outbox_events` row looks in the app: the in-app route it
 * opens, the notification switch it belongs to, and the text that may leave
 * our servers in a phone alert.
 */
final class CustomerNotifications
{
    /** Notification switch per type (`NotificationPreferences`); types not listed are always sent. */
    private const PREFERENCES = [
        'quotationPublished' => 'quotations',
        'quotationRevised' => 'quotations',
        'quotationExpiring' => 'quotations',
        'bookingConfirmed' => 'bookings',
        'bookingChanged' => 'bookings',
        'serviceCompleted' => 'bookings',
        'reviewRequest' => 'bookings',
        'message' => 'messages',
    ];

    /**
     * Types whose text staff typed freely. It could hold a phone number or an
     * address, and an alert passes through Google and shows on a locked
     * screen, so the alert says this instead; the app shows the full text.
     */
    private const PUSH_BODIES = [
        'message' => 'Open CatApp to read it.',
        'clarificationRequested' => 'Open CatApp to see what we need.',
        'supportUpdate' => 'Open CatApp for the details.',
        'bookingChanged' => 'Open CatApp for the details.',
    ];

    public static function preference(string $type): ?string
    {
        return self::PREFERENCES[$type] ?? null;
    }

    public static function pushBody(string $type, string $body): string
    {
        return self::PUSH_BODIES[$type] ?? $body;
    }

    /** @return array<string, mixed> */
    public static function payload(mixed $raw): array
    {
        $payload = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($payload) ? $payload : [];
    }

    /**
     * App route: bookings and proposals live under their event there.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function deepLink(string $type, ?string $link, array $payload): ?string
    {
        $eventId = is_string($payload['eventId'] ?? null) ? $payload['eventId'] : null;
        if ($link === null || preg_match('#^/(bookings|proposals)/([^/]+)$#', $link, $m) !== 1) {
            return $link;
        }
        if ($eventId === null) {
            return null;
        }

        return "/events/{$eventId}/{$m[1]}/{$m[2]}".($type === 'reviewRequest' ? '/review' : '');
    }

    /** The customer has read the whole conversation: its "new message" notifications are read too. */
    public static function conversationRead(string $customerId, string $conversationId): void
    {
        DB::table('outbox_events')
            ->where('recipient_type', 'customer')->where('recipient_id', $customerId)
            ->where('type', 'message')->whereNull('read_at')
            ->where('payload->conversationId', $conversationId)
            ->update(['read_at' => Carbon::now()]);
    }
}
