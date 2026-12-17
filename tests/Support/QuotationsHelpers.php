<?php

declare(strict_types=1);

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Quotations\Database\Seeders\CommissionRuleSeeder;
use App\Modules\Sourcing\Models\QuotationRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Quotations (WP-B) test helpers, prefixed `quotationsWp`. The shared M2
 * factories (`sourcing*`, `quotationsSubmitted()`, `quotationsApproved()`, …)
 * live in SourcingHelpers.php.
 */

/**
 * One verified event (catering), one partner with a user, and a `sent`
 * invitation for it.
 *
 * @return array{event: Event, sr: ServiceRequest, partner: ServicePartner, user: User, inv: QuotationRequest, executive: User}
 */
function quotationsWpScene(string $service = 'catering', array $eventOptions = []): array
{
    $event = sourcingVerifiedEvent([$service], $eventOptions);
    $sr = sourcingServiceRequest($event, $service);
    $partner = sourcingPartner($service);
    $inv = sourcingInvitation($sr, $partner);

    return [
        'event' => $event,
        'sr' => $sr,
        'partner' => $partner,
        'user' => sourcingPartnerUser($partner),
        'inv' => $inv,
        'executive' => User::query()->findOrFail($event->assigned_executive_id),
    ];
}

/** Seeds the starting commission rules (needs the catalogue). */
function quotationsWpSeedRules(): void
{
    sourcingSeedCatalog();
    (new CommissionRuleSeeder)->run();
}

/** An active staff user with exactly these extra permissions (no role). */
function quotationsWpStaffWith(array $permissions, string $name = 'Staff Member'): User
{
    $user = staffUser([]);
    $user->forceFill(['name' => $name])->save();
    $user->syncExtraPermissions($permissions);

    return $user->refresh();
}

/** @return list<object> outbox rows of a type */
function quotationsWpOutbox(string $type): array
{
    return DB::table('outbox_events')->where('type', $type)->orderBy('created_at')->get()->all();
}

/** @return object|null the task row of an auto key */
function quotationsWpTask(string $autoKey): ?object
{
    return DB::table('tasks')->where('auto_key', $autoKey)->orderByDesc('created_at')->first();
}

/** A fresh Idempotency-Key header. */
function quotationsWpKey(): array
{
    return ['Idempotency-Key' => 'k-'.Str::random(20)];
}

/**
 * Walks a decoded JSON payload and returns every key that appears anywhere.
 *
 * @return list<string>
 */
function quotationsWpKeys(mixed $data): array
{
    $keys = [];
    $walk = function (mixed $node) use (&$walk, &$keys): void {
        if (! is_array($node)) {
            return;
        }
        foreach ($node as $k => $v) {
            if (is_string($k)) {
                $keys[$k] = true;
            }
            $walk($v);
        }
    };
    $walk($data);

    return array_keys($keys);
}
