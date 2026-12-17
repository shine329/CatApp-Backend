<?php

declare(strict_types=1);

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Models\Quotation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * WP-C (Proposals) test helpers. The WP0 factories in SourcingHelpers.php
 * (`sourcingScenario`, `quotationsApproved`, `proposalsPublished`, …) build
 * the data; these add HTTP shortcuts. Prefix `proposalsT*` keeps them apart
 * from the WP0 `proposals*` factories.
 */

/** An operations manager (proposals.*, events.view.all, internal.finance.view, bookings.confirm). */
function proposalsTOps(string $name = 'Omar Operations'): User
{
    $user = staffUser(['operations_manager']);
    $user->forceFill(['name' => $name])->save();

    return $user->refresh();
}

/** Sends a staff `/admin` request as `$user` (guards reset first). */
function proposalsTAdmin(User $user, string $method, string $uri, array $data = [], array $headers = []): TestResponse
{
    forgetGuards();

    return test()->actingAs($user, 'staff')->json($method, '/api/v1/admin'.$uri, $data, $headers);
}

/** A fresh Idempotency-Key header. */
function proposalsTKey(?string $key = null): array
{
    return ['Idempotency-Key' => $key ?? (string) Str::uuid()];
}

/**
 * A verified event with approved quotations for each service and an
 * operations manager; optionally an app customer owning the event.
 *
 * @param  list<string>  $services
 * @return array{event: Event, ops: User, executive: User, quotations: array<string, Quotation>, token: string|null}
 */
function proposalsTReady(array $services = ['catering'], bool $appCustomer = false): array
{
    $app = $appCustomer ? sourcingAppCustomer() : null;
    $s = sourcingScenario($services, false, $app !== null ? ['customer' => $app['customer']] : []);

    return [
        'event' => $s['event'],
        'ops' => proposalsTOps(),
        'executive' => $s['executive'],
        'quotations' => $s['quotations'],
        'token' => $app['token'] ?? null,
    ];
}

/** Creates a proposal over HTTP and returns its `Proposal` body. */
function proposalsTCreate(User $user, string $eventId): array
{
    return proposalsTAdmin($user, 'POST', "/events/{$eventId}/proposals")->assertCreated()->json('data');
}

/** Creates, submits (auto-approved below threshold) and publishes; returns the published `Proposal`. */
function proposalsTPublish(User $user, string $eventId): array
{
    $p = proposalsTCreate($user, $eventId);
    proposalsTAdmin($user, 'POST', "/proposals/{$p['id']}/submit-for-approval")->assertNoContent();

    return proposalsTAdmin($user, 'POST', "/proposals/{$p['id']}/publish", [], proposalsTKey())->assertOk()->json('data');
}

/** Outbox rows of a type for a recipient type. @return list<object> */
function proposalsTOutbox(string $type, ?string $recipientType = null): array
{
    return DB::table('outbox_events')->where('type', $type)
        ->when($recipientType !== null, fn ($q) => $q->where('recipient_type', $recipientType))
        ->orderBy('created_at')->get()->all();
}

/**
 * Every key at any depth of a decoded JSON value.
 *
 * @return list<string>
 */
function proposalsTKeys(mixed $value): array
{
    $keys = [];
    if (is_array($value)) {
        foreach ($value as $k => $v) {
            if (is_string($k)) {
                $keys[] = $k;
            }
            array_push($keys, ...proposalsTKeys($v));
        }
    }

    return $keys;
}
