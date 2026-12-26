<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Push;

use App\Modules\Customers\Domain\NotificationPreferences;
use App\Modules\Identity\Models\Device;
use App\Modules\Notifications\Support\CustomerNotifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Phone alerts for customer `outbox_events` rows.
 *
 *   - `queue()` runs inside the caller's transaction: delivery starts after
 *     commit and after the response, so a rolled-back write alerts nobody and
 *     no request waits for or fails because of Firebase;
 *   - only rows recorded while alerts are switched on are sent, never a
 *     backlog; each at most once (`dispatched_at` is claimed first);
 *   - recipients: the customer's installations that are still signed in;
 *   - the customer's notification switches are respected (the notification
 *     stays in the app's list either way).
 */
final class CustomerPush
{
    public function __construct(private readonly PushSender $sender) {}

    public static function queue(string $outboxId): void
    {
        if (! app(PushSender::class)->enabled()) {
            return;
        }
        DB::afterCommit(fn () => DeliverPush::dispatchAfterResponse($outboxId));
    }

    public function deliver(string $outboxId): void
    {
        try {
            $this->attempt($outboxId);
        } catch (Throwable $e) {
            Log::warning('Phone alert failed', ['outboxId' => $outboxId, 'error' => $e::class]);
        }
    }

    private function attempt(string $outboxId): void
    {
        $claimed = DB::table('outbox_events')->where('id', $outboxId)->where('recipient_type', 'customer')
            ->whereNull('dispatched_at')->update(['dispatched_at' => Carbon::now()]);
        $row = $claimed === 1 ? DB::table('outbox_events')->where('id', $outboxId)->first() : null;
        if ($row === null || $row->read_at !== null) {
            return;
        }
        $customer = DB::table('customers')->where('id', $row->recipient_id)->first(['account_id', 'app_notification_preferences']);
        if ($customer === null || $customer->account_id === null) {
            return;
        }
        $type = (string) $row->type;
        $stored = CustomerNotifications::payload($customer->app_notification_preferences);
        $preference = CustomerNotifications::preference($type);
        if ($preference !== null && ! NotificationPreferences::resolve($stored)[$preference]) {
            return;
        }

        $payload = CustomerNotifications::payload($row->payload);
        $link = CustomerNotifications::deepLink($type, $row->link !== null ? (string) $row->link : null, $payload);
        $data = ['type' => $type, 'notificationId' => (string) $row->id];
        foreach (['link' => $link, 'eventId' => $payload['eventId'] ?? null] as $key => $value) {
            if (is_string($value)) {
                $data[$key] = $value;
            }
        }
        // Several messages in one chat replace each other instead of piling up.
        $conversation = $payload['conversationId'] ?? null;
        $tag = $type === 'message' && is_string($conversation) ? "chat-{$conversation}" : (string) $row->id;

        $devices = Device::query()
            ->where('owner_type', 'customer_account')->where('owner_id', $customer->account_id)
            ->whereNotNull('fcm_token')->whereNull('revoked_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('personal_access_tokens')
                ->whereColumn('personal_access_tokens.device_id', 'devices.id')
                ->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now())))
            ->get();
        foreach ($devices as $device) {
            $target = (string) $device->fcm_token;
            $result = $this->sender->send($target, (string) $row->title, CustomerNotifications::pushBody($type, (string) $row->body), $data, $tag);
            if ($result === PushResult::Gone) {
                // Unless the app registered again in the meantime.
                Device::query()->whereKey($device->id)->where('fcm_token', $target)->update(['fcm_token' => null]);
            }
        }
    }
}
