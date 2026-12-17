<?php

declare(strict_types=1);

use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * WP-A (Sourcing) HTTP helpers. The model factories live in
 * SourcingHelpers.php (WP0).
 */

/** An ISO instant `$hours` from now (UTC, `Z`). */
function sourcingDeadline(int $hours = 48): string
{
    return Carbon::now()->addHours($hours)->utc()->toIso8601ZuluString();
}

/**
 * `POST /admin/service-requests/{id}/invitations` as `$actor` with an Idempotency-Key.
 *
 * @param  list<string>  $partnerIds
 */
function sourcingSend(User $actor, ServiceRequest $sr, array $partnerIds, ?string $deadline = null, ?string $key = null): TestResponse
{
    return test()->actingAs($actor, 'staff')->postJson(
        "/api/v1/admin/service-requests/{$sr->id}/invitations",
        ['partnerIds' => $partnerIds, 'deadline' => $deadline ?? sourcingDeadline()],
        ['Idempotency-Key' => $key ?? (string) Str::uuid()],
    );
}
