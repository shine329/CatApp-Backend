<?php

declare(strict_types=1);

namespace App\Modules\Comms\Support;

use App\Modules\Comms\Models\Conversation;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Get-or-create for each kind of conversation, safe when two requests race (`thread_key` is unique). */
final class Threads
{
    public static function forEvent(Event $event): Conversation
    {
        self::ensureForEvents([$event->id => $event->customer_id]);

        return Conversation::query()->where('thread_key', self::eventKey($event->id))->firstOrFail();
    }

    /** @param array<string, string> $events event id => customer id */
    public static function ensureForEvents(array $events): void
    {
        $rows = [];
        foreach ($events as $eventId => $customerId) {
            $rows[] = self::row(Conversation::CUSTOMER, self::eventKey((string) $eventId), ['customer_id' => $customerId, 'event_id' => (string) $eventId]);
        }
        if ($rows !== []) {
            DB::table('conversations')->insertOrIgnore($rows);
        }
    }

    /** The customer's conversation that is not about one event. */
    public static function general(Customer $customer): Conversation
    {
        return self::firstOrCreate(Conversation::CUSTOMER, self::generalKey($customer->id), ['customer_id' => $customer->id]);
    }

    public static function forPartner(ServicePartner $partner, ?Event $event = null, ?ServiceRequest $sr = null): Conversation
    {
        $key = "partner:{$partner->id}:".($event->id ?? '-').':'.($sr->id ?? '-');

        return self::firstOrCreate(Conversation::PARTNER, $key, ['partner_id' => $partner->id, 'event_id' => $event?->id, 'service_request_id' => $sr?->id]);
    }

    public static function eventKey(string $eventId): string
    {
        return "event:{$eventId}";
    }

    public static function generalKey(string $customerId): string
    {
        return "customer:{$customerId}";
    }

    /** @param array<string, string|null> $links */
    private static function firstOrCreate(string $channel, string $key, array $links): Conversation
    {
        DB::table('conversations')->insertOrIgnore([self::row($channel, $key, $links)]);

        return Conversation::query()->where('thread_key', $key)->firstOrFail();
    }

    /**
     * @param  array<string, string|null>  $links
     * @return array<string, mixed>
     */
    private static function row(string $channel, string $key, array $links): array
    {
        $now = Carbon::now();

        return ['id' => (string) Str::ulid(), 'channel' => $channel, 'thread_key' => $key, ...$links, 'created_at' => $now, 'updated_at' => $now];
    }
}
