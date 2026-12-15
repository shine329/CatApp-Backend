<?php

declare(strict_types=1);

use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Events module test helpers (functions prefixed `events`). */

/** Seeds the catalogue (event types, services and their published forms). */
function eventsSeed(): void
{
    catalogSeed();
}

/** A date `$days` ahead in IST, as `yyyy-MM-dd`. */
function eventsDate(int $days = 30): string
{
    return Carbon::now('Asia/Kolkata')->addDays($days)->format('Y-m-d');
}

/** @return array<string, mixed> valid answers to the seeded catering form */
function eventsCateringAnswers(array $overrides = []): array
{
    return ['guests' => 200, 'mealType' => ['Dinner'], 'foodPreference' => 'Vegetarian only', 'serviceStyle' => 'Buffet', ...$overrides];
}

/**
 * A console `EventInput` for `POST /admin/events`.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function eventsStaffInput(array $overrides = []): array
{
    return [
        'name' => 'Asha & Rahul wedding',
        'categoryId' => 'wedding',
        'date' => eventsDate(),
        'dateFlexible' => false,
        'startTime' => '18:00',
        'endTime' => '22:00',
        'guestCount' => 250,
        'location' => 'Kochi',
        'venueName' => 'Le Meridien',
        'setting' => 'indoor',
        'description' => 'Evening ceremony',
        'budget' => ['mode' => 'range', 'rangeMin' => 50000000, 'rangeMax' => 80000000, 'flexible' => true],
        'preferences' => ['Vegetarian'],
        'leadSource' => 'phone',
        'priority' => 'normal',
        'services' => [['serviceCategoryId' => 'catering', 'answers' => eventsCateringAnswers(), 'notes' => '']],
        'attachments' => [],
        'submit' => true,
        ...$overrides,
    ];
}

/**
 * Creates an event through `POST /admin/events` as `$staff` (super admin by default).
 *
 * @param  array<string, mixed>  $overrides
 */
function eventsCreate(array $overrides = [], ?User $staff = null, ?Customer $customer = null): Event
{
    $staff ??= staffUser();
    $customer ??= customersMake();
    $id = test()->actingAs($staff, 'staff')
        ->postJson('/api/v1/admin/events', eventsStaffInput(['customerId' => $customer->id, ...$overrides]))
        ->assertCreated()
        ->json('data.id');
    forgetGuards();

    return Event::query()->findOrFail($id);
}

/** Sends an `/app` request with the customer's token. */
function eventsApp(string $token, string $method, string $uri, array $data = [], array $headers = []): TestResponse
{
    // The customer guard caches the user per test; start from the token every time.
    forgetGuards();

    return test()->withToken($token)->json($method, '/api/v1/app'.$uri, $data, $headers);
}

/**
 * Creates and fills an app draft that passes submission checks; returns the
 * saved `AppEvent`.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function eventsAppDraft(string $token, array $overrides = []): array
{
    $draft = eventsApp($token, 'POST', '/events', ['categoryId' => 'wedding'])->assertCreated()->json('data');

    return eventsApp($token, 'PATCH', "/events/{$draft['id']}", [
        'name' => 'Our wedding',
        'date' => eventsDate(45),
        'guestCount' => 300,
        'location' => 'Thrissur',
        'setting' => 'outdoor',
        'categoryAnswers' => ['tradition' => 'Hindu'],
        'budget' => ['mode' => 'amount', 'amount' => 90000000, 'flexible' => false],
        'serviceCategoryIds' => ['catering'],
        'serviceAnswers' => ['catering' => eventsCateringAnswers()],
        ...$overrides,
    ], ['If-Unmodified-Since-Version' => (string) $draft['version']])->assertOk()->json('data');
}

/** Submits an app draft with an Idempotency-Key. */
function eventsAppSubmit(string $token, string $eventId, ?string $key = null): TestResponse
{
    return eventsApp($token, 'POST', "/events/{$eventId}/submit", [], ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
}

/** @return list<object> outbox rows of a type */
function eventsOutbox(string $type): array
{
    return DB::table('outbox_events')->where('type', $type)->orderBy('created_at')->get()->all();
}
