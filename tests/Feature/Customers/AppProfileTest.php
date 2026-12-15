<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Customers\Models\Customer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function customersProfileBody(array $overrides = []): array
{
    return [
        'userId' => 'ignored',
        'fullName' => 'Anita Menon',
        'countryCode' => '+1',
        'phone' => '0000000000',
        'email' => 'anita@example.com',
        'language' => 'ml',
        'city' => 'Kochi',
        'photoUrl' => null,
        'addresses' => [['id' => 'new', 'label' => 'Home', 'line1' => '12 MG Road', 'line2' => 'Near park', 'city' => 'Kochi', 'state' => 'Kerala', 'postalCode' => '682001']],
        'notificationPreferences' => ['promotions' => true, 'messages' => false, 'unknown' => true],
        'deletionRequestedAt' => '2026-01-01T00:00:00Z',
        ...$overrides,
    ];
}

// ------------------------------------------------------------------ linking (§ 4.2)

it('links a staff-created customer when the customer signs in with the same phone', function () {
    $c = customersMake(['phone' => '+919876543210']);

    $session = customerSignIn('9876543210');

    expect($c->refresh()->account_id)->toBe($session['customer']['id']);
    $log = AuditLog::query()->where('action', 'customer.account_linked')->sole();
    expect($log->entity_id)->toBe($c->id)
        ->and($log->actor_type)->toBe('customer')
        ->and($log->actor_id)->toBe($session['customer']['id']);
});

it('does not link merged records or records of another number', function () {
    $target = customersMake(['phone' => '+919800000000']);
    $merged = customersMake(['phone' => '+919876543210', 'status' => 'merged', 'merged_into_id' => $target->id]);

    customerSignIn('9876543210');

    expect($merged->refresh()->account_id)->toBeNull()
        ->and($target->refresh()->account_id)->toBeNull()
        ->and(AuditLog::query()->where('action', 'customer.account_linked')->exists())->toBeFalse();
});

it('links only once across repeated sign-ins', function () {
    customersMake(['phone' => '+919876543210']);
    customerSignIn('9876543210');
    $this->travel(31)->seconds();
    customerSignIn('9876543210');

    expect(AuditLog::query()->where('action', 'customer.account_linked')->count())->toBe(1);
});

// ------------------------------------------------------------------ GET /app/me

it('returns an empty profile before the customer record exists', function () {
    $session = customerSignIn('9876543210');

    $this->withToken($session['token'])->getJson('/api/v1/app/me')
        ->assertOk()
        ->assertExactJson(['data' => [
            'userId' => $session['customer']['id'],
            'fullName' => '',
            'countryCode' => '+91',
            'phone' => '9876543210',
            'email' => '',
            'language' => 'en',
            'city' => '',
            'photoUrl' => null,
            'addresses' => [],
            'notificationPreferences' => [
                'quotations' => true, 'bookings' => true, 'payments' => true, 'messages' => true,
                'checklistReminders' => true, 'eventReminders' => true, 'collaboration' => true, 'promotions' => false,
            ],
            'deletionRequestedAt' => null,
        ]]);

    expect(Customer::query()->count())->toBe(0);
});

it('needs a customer token', function () {
    $this->getJson('/api/v1/app/me')->assertUnauthorized();
    $this->putJson('/api/v1/app/me', customersProfileBody())->assertUnauthorized();
});

it('shows a staff-created record linked later, and never staff-only fields', function () {
    $session = customerSignIn('9876543210');
    customersMake(['name' => 'Anita Menon', 'phone' => '+919876543210', 'city' => 'Thrissur', 'email' => 'anita@example.com']);

    $data = $this->withToken($session['token'])->getJson('/api/v1/app/me')->assertOk()->json('data');

    expect($data)->toMatchArray(['fullName' => 'Anita Menon', 'city' => 'Thrissur', 'email' => 'anita@example.com'])
        ->and(array_keys($data))->toBe([
            'userId', 'fullName', 'countryCode', 'phone', 'email', 'language', 'city', 'photoUrl',
            'addresses', 'notificationPreferences', 'deletionRequestedAt',
        ]);
});

// ------------------------------------------------------------------ PUT /app/me

it('creates the CRM record as a mobile_app lead on the first profile save', function () {
    $session = customerSignIn('9876543210');

    $data = $this->withToken($session['token'])->putJson('/api/v1/app/me', customersProfileBody())
        ->assertOk()
        ->json('data');

    expect($data)->toMatchArray([
        'userId' => $session['customer']['id'],
        'fullName' => 'Anita Menon',
        'countryCode' => '+91',
        'phone' => '9876543210',
        'email' => 'anita@example.com',
        'language' => 'ml',
        'city' => 'Kochi',
        'deletionRequestedAt' => null,
    ])
        ->and($data['addresses'][0])->toMatchArray(['label' => 'Home', 'line1' => '12 MG Road', 'line2' => 'Near park', 'postalCode' => '682001'])
        ->and($data['addresses'][0]['id'])->not->toBe('new')
        ->and($data['notificationPreferences'])->toMatchArray(['promotions' => true, 'messages' => false, 'quotations' => true])
        ->and($data['notificationPreferences'])->not->toHaveKey('unknown');

    $c = Customer::query()->sole();
    expect($c->account_id)->toBe($session['customer']['id'])
        ->and($c->lead_source->value)->toBe('mobile_app')
        ->and($c->status->value)->toBe('lead')
        ->and($c->created_by_id)->toBeNull()
        ->and($c->phone_e164)->toBe('+919876543210')
        ->and($c->reference)->toStartWith('CUS-');

    expect(AuditLog::query()->where('action', 'customer.created')->sole()->actor_type)->toBe('customer')
        ->and(AuditLog::query()->where('action', 'customer.profile_updated')->sole()->actor_id)->toBe($session['customer']['id']);

    // Staff see it, marked as app-created.
    $this->actingAs(staffUser(), 'staff')->getJson("/api/v1/admin/customers/{$c->id}")
        ->assertJsonPath('data.customer.createdBy', 'system')
        ->assertJsonPath('data.customer.appLinked', true);
});

it('updates the same record on later saves', function () {
    $session = customerSignIn('9876543210');
    $this->withToken($session['token'])->putJson('/api/v1/app/me', customersProfileBody())->assertOk();
    $this->withToken($session['token'])->putJson('/api/v1/app/me', customersProfileBody(['fullName' => 'Anita K Menon', 'email' => '', 'addresses' => []]))
        ->assertOk()
        ->assertJsonPath('data.fullName', 'Anita K Menon')
        ->assertJsonPath('data.email', '')
        ->assertJsonPath('data.addresses', []);

    expect(Customer::query()->count())->toBe(1)
        ->and(Customer::query()->sole()->email_hash)->toBeNull();
});

it('uses an existing staff record with the same phone instead of creating one', function () {
    $session = customerSignIn('9876543210');
    $staffMade = customersMake(['name' => 'From staff', 'phone' => '+919876543210', 'lead_source' => 'phone']);

    $this->withToken($session['token'])->putJson('/api/v1/app/me', customersProfileBody())->assertOk();

    expect(Customer::query()->count())->toBe(1)
        ->and($staffMade->refresh()->name)->toBe('Anita Menon')
        ->and($staffMade->lead_source->value)->toBe('phone')
        ->and($staffMade->account_id)->toBe($session['customer']['id']);
});

it('makes staff create of the same phone a 409 once the app created the record', function () {
    $session = customerSignIn('9876543210');
    $this->withToken($session['token'])->putJson('/api/v1/app/me', customersProfileBody())->assertOk();
    forgetGuards();

    $this->actingAs(staffUser(), 'staff')->postJson('/api/v1/admin/customers', [
        'name' => 'Anita', 'phone' => '9876543210', 'city' => 'Kochi', 'leadSource' => 'phone',
    ])->assertConflict()->assertJsonPath('errors.phone', ['Duplicate']);
});

it('validates the profile with the mobile messages', function () {
    $session = customerSignIn('9876543210');

    $this->withToken($session['token'])->putJson('/api/v1/app/me', customersProfileBody(['fullName' => ' A ']))
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'Enter your full name.', 'errors' => ['fullName' => ['Enter your full name.']]]);

    $this->withToken($session['token'])->putJson('/api/v1/app/me', customersProfileBody(['email' => 'not-an-email']))
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'Enter a valid email address.', 'errors' => ['email' => ['Enter a valid email address.']]]);

    $this->withToken($session['token'])->putJson('/api/v1/app/me', customersProfileBody(['language' => 'fr']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['language']);

    expect(Customer::query()->count())->toBe(0);
});

it('sets the photo from one of the caller\'s own image uploads only', function () {
    Storage::fake('s3_private');
    $session = customerSignIn('9876543210');
    $upload = $this->withToken($session['token'])->post('/api/v1/app/uploads', [
        'file' => UploadedFile::fake()->image('me.png', 200, 200),
        'purpose' => 'avatar',
    ], ['Accept' => 'application/json'])->assertCreated()->json('data');

    $this->withToken($session['token'])->putJson('/api/v1/app/me', customersProfileBody(['photoUrl' => $upload['url']]))
        ->assertOk()
        ->assertJsonPath('data.photoUrl', $upload['url']);

    $this->withToken($session['token'])->putJson('/api/v1/app/me', customersProfileBody(['photoUrl' => '/api/v1/app/files/01JAAAAAAAAAAAAAAAAAAAAAAA']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['photoUrl']);

    $this->withToken($session['token'])->putJson('/api/v1/app/me', customersProfileBody(['photoUrl' => null]))
        ->assertOk()
        ->assertJsonPath('data.photoUrl', null);
});
