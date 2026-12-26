<?php

declare(strict_types=1);

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Messages test helpers (functions prefixed `comms`). */

/**
 * A customer signed in to the app with a submitted event, looked after by an executive.
 *
 * @return array{token: string, event: Event, care: User, conversation: string}
 */
function commsScene(string $phone = '9876543210'): array
{
    $token = customerSignIn($phone, ['installationId' => "install-{$phone}", 'platform' => 'android'])['token'];
    $draft = eventsAppDraft($token);
    eventsAppSubmit($token, $draft['id'])->assertSuccessful();
    $care = staffUser(['customer_care']);
    commsStaff(staffUser(), 'POST', '/events/assign', ['eventIds' => [$draft['id']], 'executiveId' => $care->id])->assertSuccessful();
    $id = eventsApp($token, 'GET', "/events/{$draft['id']}/conversation")->assertOk()->json('data.id');

    return ['token' => $token, 'event' => Event::query()->findOrFail($draft['id']), 'care' => $care, 'conversation' => $id];
}

/** @param array<string, mixed> $data */
function commsStaff(User $user, string $method, string $uri, array $data = []): TestResponse
{
    forgetGuards();

    return test()->actingAs($user, 'staff')->json($method, "/api/v1/admin{$uri}", $data);
}

/** @param array<string, mixed> $data */
function commsPartner(User $user, string $method, string $uri, array $data = []): TestResponse
{
    forgetGuards();

    return test()->actingAs($user, 'partner')->json($method, "/api/v1/partner{$uri}", $data);
}

/** @param array<string, mixed> $extra */
function commsSay(string $token, string $conversation, string $text, array $extra = []): TestResponse
{
    return eventsApp($token, 'POST', "/conversations/{$conversation}/messages", ['clientId' => (string) Str::uuid(), 'text' => $text, ...$extra]);
}
