<?php

declare(strict_types=1);

namespace App\Shared\Alerts;

use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Partner alerts outside the console (M3b § B1): email now, other channels
 * (WhatsApp) by adding a `PartnerAlertChannel` and a config entry.
 *
 *   - `send()` may be called inside a transaction: delivery is registered
 *     after commit (a rolled-back write alerts nobody) and runs after the
 *     HTTP response (`DeliverPartnerAlert`, dispatched after response), so
 *     no queue worker is needed and a request never fails or waits because
 *     of email;
 *   - channels: `config('catapp.partner_alerts.channels')`
 *     (`PARTNER_ALERT_CHANNELS`, default `email`; empty = off), resolved
 *     through `catapp.partner_alerts.drivers`;
 *   - recipients: the partner's active users with an email (there is no
 *     notification-preference setting yet), else the business email;
 *   - dedupe: one `partner_alert_log` row per (partner, channel, dedupe key);
 *     a key already sent, pending or skipped is never sent again, a failed
 *     one may be retried;
 *   - failures are logged as "Partner alert {channel} failed" with the
 *     partner id and type, never a recipient address.
 */
final class PartnerAlerts
{
    public static function send(PartnerAlert $alert): void
    {
        DB::afterCommit(function () use ($alert): void {
            DeliverPartnerAlert::dispatchAfterResponse($alert);
        });
    }

    /** `{PARTNER_PORTAL_URL}{path}`. */
    public static function link(string $path): string
    {
        $base = rtrim((string) config('catapp.partner_portal_url'), '/');

        return $base.'/'.ltrim($path, '/');
    }

    /** Delivers on every configured channel now. Never throws. */
    public static function deliver(PartnerAlert $alert): void
    {
        foreach (self::channels() as $channel) {
            try {
                self::deliverOn($channel, $alert);
            } catch (Throwable $e) {
                self::logFailure($channel->name(), $alert, $e);
            }
        }
    }

    /** @return list<PartnerAlertChannel> */
    public static function channels(): array
    {
        /** @var array<string, class-string> $drivers */
        $drivers = (array) config('catapp.partner_alerts.drivers', []);
        $out = [];
        foreach ((array) config('catapp.partner_alerts.channels', []) as $name) {
            $name = is_string($name) ? strtolower(trim($name)) : '';
            if ($name === '') {
                continue;
            }
            $class = $drivers[$name] ?? null;
            $channel = $class !== null ? app($class) : null;
            if (! $channel instanceof PartnerAlertChannel) {
                Log::warning('Unknown partner alert channel', ['channel' => $name]);

                continue;
            }
            $out[] = $channel;
        }

        return $out;
    }

    /**
     * Active partner users with an email; else the business email.
     *
     * @return list<PartnerAlertRecipient>
     */
    public static function recipients(string $partnerId): array
    {
        $users = User::query()
            ->where('partner_id', $partnerId)
            ->where('status', UserStatus::Active->value)
            ->where('email', '<>', '')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'phone']);
        $out = [];
        foreach ($users as $u) {
            $out[] = new PartnerAlertRecipient($u->name, $u->email, $u->phone);
        }
        if ($out !== []) {
            return $out;
        }
        $partner = ServicePartner::query()->find($partnerId);
        if ($partner !== null && trim($partner->email) !== '') {
            return [new PartnerAlertRecipient($partner->contact_name !== '' ? $partner->contact_name : $partner->business_name, $partner->email, $partner->phone !== '' ? $partner->phone : null)];
        }

        return [];
    }

    private static function deliverOn(PartnerAlertChannel $channel, PartnerAlert $alert): void
    {
        $name = $channel->name();
        if (! self::claim($name, $alert)) {
            return;
        }
        try {
            $count = $channel->send($alert, self::recipients($alert->partnerId));
        } catch (Throwable $e) {
            self::finish($name, $alert, 'failed', 0, self::clean($e));
            self::logFailure($name, $alert, $e);

            return;
        }
        self::finish($name, $alert, $count > 0 ? 'sent' : 'skipped', $count, null);
    }

    /** Takes the (partner, channel, key) slot: new, or a failed one being retried. */
    private static function claim(string $channel, PartnerAlert $alert): bool
    {
        $now = Carbon::now();
        $inserted = DB::table('partner_alert_log')->insertOrIgnore([
            'id' => strtolower((string) Str::ulid()),
            'partner_id' => $alert->partnerId,
            'channel' => $channel,
            'type' => mb_substr($alert->type, 0, 48),
            'dedupe_key' => mb_substr($alert->dedupeKey, 0, 191),
            'status' => 'pending',
            'recipients' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if ($inserted > 0) {
            return true;
        }

        return self::slot($channel, $alert)->where('status', 'failed')->update(['status' => 'pending', 'error' => null, 'updated_at' => $now]) > 0;
    }

    private static function finish(string $channel, PartnerAlert $alert, string $status, int $count, ?string $error): void
    {
        self::slot($channel, $alert)->update([
            'status' => $status,
            'recipients' => min($count, 65535),
            'error' => $error,
            'sent_at' => $status === 'sent' ? Carbon::now() : null,
            'updated_at' => Carbon::now(),
        ]);
    }

    private static function slot(string $channel, PartnerAlert $alert): Builder
    {
        return DB::table('partner_alert_log')
            ->where('partner_id', $alert->partnerId)
            ->where('channel', $channel)
            ->where('dedupe_key', mb_substr($alert->dedupeKey, 0, 191));
    }

    private static function logFailure(string $channel, PartnerAlert $alert, Throwable $e): void
    {
        Log::error("Partner alert {$channel} failed", [
            'partner_id' => $alert->partnerId,
            'type' => $alert->type,
            'dedupe_key' => $alert->dedupeKey,
            'exception' => $e::class,
            'message' => self::clean($e),
        ]);
    }

    /** The exception message without any email address, at most 500 characters. */
    private static function clean(Throwable $e): string
    {
        $message = preg_replace('/[^\s<>"\'@]+@[^\s<>"\'@]+/u', '[address]', $e->getMessage()) ?? '';

        return mb_substr($message, 0, 500);
    }
}
