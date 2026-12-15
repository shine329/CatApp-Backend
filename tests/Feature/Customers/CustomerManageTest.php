<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Queries\DuplicateCustomers;
use App\Modules\Identity\Domain\UserStatus;
use App\Shared\Security\BlindIndex;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

function customersValidInput(array $overrides = []): array
{
    return [
        'name' => 'Anita Menon',
        'phone' => '98765 43210',
        'email' => 'anita@example.com',
        'city' => 'Kochi',
        'leadSource' => 'whatsapp',
        'preferences' => ['Vegetarian', 'Vegetarian', ' Outdoor '],
        ...$overrides,
    ];
}

// ------------------------------------------------------------------ detail

it('shows the customer detail with notes, addresses and possible duplicates', function () {
    $exec = staffUser(['customer_care']);
    $c = customersMake(['name' => 'Anita Menon', 'phone' => '+919876543210', 'email' => 'anita@example.com', 'assigned_executive_id' => $exec->id]);
    $dup = customersMake(['name' => 'anita menon']);
    customersMake(['name' => 'Gone', 'email' => 'anita@example.com', 'status' => 'merged', 'merged_into_id' => $c->id]);
    $c->addresses()->create(['label' => 'Home', 'line1' => '12 MG Road', 'city' => 'Kochi', 'state' => 'Kerala', 'postal_code' => '682001']);

    $data = $this->actingAs(staffUser(['operations_manager']), 'staff')
        ->getJson("/api/v1/admin/customers/{$c->id}")
        ->assertOk()
        ->json('data');

    expect($data['contactVisible'])->toBeTrue()
        ->and($data['executive'])->toBe(['id' => $exec->id, 'name' => $exec->name, 'avatarColor' => '#4F46E5'])
        ->and($data['customer'])->toMatchArray([
            'id' => $c->id,
            'reference' => $c->reference,
            'phone' => '+919876543210',
            'email' => 'anita@example.com',
            'addresses' => [['id' => $c->addresses()->value('id'), 'label' => 'Home', 'line1' => '12 MG Road', 'city' => 'Kochi', 'state' => 'Kerala', 'pincode' => '682001']],
            'leadSource' => 'phone',
            'status' => 'lead',
            'assignedExecutiveId' => $exec->id,
            'preferences' => [],
            'internalNotes' => [],
            'createdBy' => 'system',
            'appLinked' => false,
            'version' => 1,
        ])
        ->and(collect($data['possibleDuplicates'])->pluck('id')->all())->toBe([$dup->id])
        ->and($data['events'])->toBe([])
        ->and($data['quotations'])->toBe([])
        ->and($data['activity'])->toBe([]);
});

it('masks contact data in the detail without customers.contact.view', function () {
    $c = customersMake(['phone' => '+919876543210', 'email' => 'anita@example.com']);

    $data = $this->actingAs(customersStaffWith(['customers.view', 'events.view.all']), 'staff')
        ->getJson("/api/v1/admin/customers/{$c->id}")->assertOk()->json('data');

    expect($data['contactVisible'])->toBeFalse()
        ->and($data['customer']['phone'])->toBe('•••••• 3210')
        ->and($data['customer'])->not->toHaveKey('email');
});

it('returns 404 for an unknown customer', function () {
    $this->actingAs(staffUser(), 'staff')->getJson('/api/v1/admin/customers/01JUNKNOWN0000000000000000')
        ->assertNotFound()->assertJson(['message' => 'Customer not found.']);
});

// ------------------------------------------------------------------ create

it('creates a customer with an encrypted phone and email and a CUS reference', function () {
    $staff = staffUser(['customer_care']);
    $exec = staffUser(['customer_care']);

    $data = $this->actingAs($staff, 'staff')
        ->postJson('/api/v1/admin/customers', customersValidInput(['assignedExecutiveId' => $exec->id]))
        ->assertCreated()
        ->json('data');

    $year = now('Asia/Kolkata')->format('Y');
    expect($data)->toMatchArray([
        'reference' => "CUS-{$year}-0001",
        'name' => 'Anita Menon',
        'phone' => '+919876543210',
        'email' => 'anita@example.com',
        'city' => 'Kochi',
        'leadSource' => 'whatsapp',
        'status' => 'lead',
        'assignedExecutiveId' => $exec->id,
        'preferences' => ['Vegetarian', 'Outdoor'],
        'createdBy' => $staff->id,
        'appLinked' => false,
        'version' => 1,
    ])->and($data['lastInteractionAt'])->not->toBeNull();

    $raw = DB::table('customers')->first();
    expect($raw->phone_e164)->not->toContain('9876543210')
        ->and($raw->email)->not->toContain('anita')
        ->and($raw->phone_hash)->toBe(BlindIndex::hash('+919876543210'))
        ->and($raw->phone_last4)->toBe('3210');

    $log = AuditLog::query()->where('action', 'customer.created')->sole();
    expect($log->after)->toBe(['name' => 'Anita Menon', 'leadSource' => 'whatsapp'])
        ->and($log->entity_label)->toBe("CUS-{$year}-0001")
        ->and($log->actor_id)->toBe($staff->id);
});

it('validates create input with the console messages', function () {
    $this->actingAs(staffUser(), 'staff')
        ->postJson('/api/v1/admin/customers', ['name' => ' ', 'phone' => '12345', 'email' => 'nope', 'city' => '', 'leadSource' => 'fax'])
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => 'Please correct the highlighted fields.',
            'errors' => [
                'name' => ['Name is required'],
                'phone' => ['Enter a 10-digit mobile number'],
                'email' => ['Enter a valid email'],
                'city' => ['City is required'],
                'leadSource' => ['Choose a lead source'],
            ],
        ]);

    expect(Customer::query()->count())->toBe(0);
});

it('requires an active internal user as executive', function () {
    $staff = staffUser();
    $suspended = staffUser(['customer_care'], UserStatus::Suspended);

    foreach ([$suspended->id, partnerUser()->id, 'missing'] as $id) {
        $this->actingAs($staff, 'staff')
            ->postJson('/api/v1/admin/customers', customersValidInput(['assignedExecutiveId' => $id]))
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Choose an active internal user.', 'errors' => ['assignedExecutiveId' => ['Choose an active internal user.']]]);
    }
});

it('refuses a phone used by a live customer, even with force', function () {
    $existing = customersMake(['name' => 'Rahul Nair', 'phone' => '+919876543210']);

    foreach ([false, true] as $force) {
        $this->actingAs(staffUser(), 'staff')
            ->postJson('/api/v1/admin/customers', customersValidInput(['phone' => '+91 98765 43210', 'force' => $force]))
            ->assertConflict()
            ->assertExactJson([
                'message' => "Rahul Nair ({$existing->reference}) already uses this phone number.",
                'errors' => ['phone' => ['Duplicate']],
            ]);
    }
});

it('allows the phone of a merged customer', function () {
    $target = customersMake();
    customersMake(['phone' => '+919876543210', 'status' => 'merged', 'merged_into_id' => $target->id]);

    $this->actingAs(staffUser(), 'staff')
        ->postJson('/api/v1/admin/customers', customersValidInput())
        ->assertCreated();
});

it('names the duplicate-phone record only when the caller can see it (decision 8)', function () {
    $existing = customersMake(['name' => 'Rahul Nair', 'phone' => '+919876543210']);
    $restricted = customersStaffWith(['customers.view', 'events.view.assigned']);
    $finder = app(DuplicateCustomers::class);

    $message = function ($user) use ($finder): array {
        try {
            $finder->assertPhoneFree('+919876543210', $user);
        } catch (HttpResponseException $e) {
            return $e->getResponse()->getData(true);
        }

        return [];
    };

    expect($message($restricted))->toBe(['message' => 'A customer with this phone number already exists.', 'errors' => ['phone' => ['Duplicate']]]);

    $existing->forceFill(['assigned_executive_id' => $restricted->id])->save();
    expect($message($restricted)['message'])->toBe("Rahul Nair ({$existing->reference}) already uses this phone number.");
});

it('warns about possible duplicates by email or name unless forced', function () {
    $byEmail = customersMake(['name' => 'Someone Else', 'email' => 'ANITA@example.com']);
    $byName = customersMake(['name' => 'anita menon']);
    customersMake(['name' => 'Anu']);
    $staff = staffUser();

    $response = $this->actingAs($staff, 'staff')
        ->postJson('/api/v1/admin/customers', customersValidInput())
        ->assertConflict();

    $refs = collect([$byEmail, $byName])->sortBy('reference');
    expect($response->json('message'))->toBe('Possible duplicate: '.$refs->map(fn ($c) => "{$c->name} ({$c->reference})")->implode(', ').'. Confirm to create anyway.')
        ->and($response->json('errors.duplicate'))->toBe($refs->pluck('id')->values()->all());

    $this->actingAs($staff, 'staff')
        ->postJson('/api/v1/admin/customers', customersValidInput(['force' => true]))
        ->assertCreated();
});

it('does not treat names of 3 characters or fewer as duplicates', function () {
    customersMake(['name' => 'Anu']);

    $this->actingAs(staffUser(), 'staff')
        ->postJson('/api/v1/admin/customers', customersValidInput(['name' => 'ANU', 'email' => null]))
        ->assertCreated();
});

it('replays a create with the same Idempotency-Key', function () {
    $staff = staffUser();
    $headers = ['Idempotency-Key' => 'create-customer-0001'];

    $a = $this->actingAs($staff, 'staff')->postJson('/api/v1/admin/customers', customersValidInput(), $headers)->assertCreated();
    $b = $this->actingAs($staff, 'staff')->postJson('/api/v1/admin/customers', customersValidInput(), $headers)->assertCreated();

    expect($b->json('data.id'))->toBe($a->json('data.id'))
        ->and(Customer::query()->count())->toBe(1);
});

it('needs customers.manage to create', function () {
    $this->actingAs(customersStaffWith(['customers.view', 'events.view.all']), 'staff')
        ->postJson('/api/v1/admin/customers', customersValidInput())
        ->assertForbidden();
});

// ------------------------------------------------------------------ update

it('updates only changed fields, bumps the version and audits masked contact values', function () {
    $c = customersMake(['name' => 'Anita', 'phone' => '+919876543210', 'email' => 'a@example.com']);

    $data = $this->actingAs(staffUser(), 'staff')
        ->patchJson("/api/v1/admin/customers/{$c->id}", [
            'name' => 'Anita Menon',
            'phone' => '9812345678',
            'email' => 'anita@example.com',
            'city' => 'Kochi',
            'status' => 'active',
            'addresses' => [['label' => 'Home', 'line1' => '12 MG Road', 'city' => 'Kochi', 'state' => 'Kerala', 'pincode' => '682001']],
        ], ['If-Unmodified-Since-Version' => '1'])
        ->assertOk()
        ->json('data');

    expect($data)->toMatchArray(['name' => 'Anita Menon', 'phone' => '+919812345678', 'email' => 'anita@example.com', 'status' => 'active', 'version' => 2])
        ->and($data['addresses'][0])->toMatchArray(['label' => 'Home', 'line1' => '12 MG Road', 'pincode' => '682001']);

    $log = AuditLog::query()->where('action', 'customer.updated')->sole();
    expect($log->before)->toMatchArray(['name' => 'Anita', 'phone' => '•••••• 3210', 'email' => 'a•••@example.com', 'status' => 'lead', 'addresses' => []])
        ->and($log->after)->toMatchArray(['name' => 'Anita Menon', 'phone' => '•••••• 5678', 'email' => 'a•••@example.com', 'status' => 'active'])
        ->and($log->after)->not->toHaveKey('city');

    expect(Customer::query()->find($c->id)->phone_hash)->toBe(BlindIndex::hash('+919812345678'));
});

it('keeps the version and writes no audit when nothing changed', function () {
    $c = customersMake(['name' => 'Anita']);

    $this->actingAs(staffUser(), 'staff')
        ->patchJson("/api/v1/admin/customers/{$c->id}", ['name' => 'Anita'])
        ->assertOk()
        ->assertJsonPath('data.version', 1);

    expect(AuditLog::query()->where('action', 'customer.updated')->exists())->toBeFalse();
});

it('returns 409 for a stale version and 400 for a malformed one', function () {
    $c = customersMake();
    $staff = staffUser();

    $this->actingAs($staff, 'staff')
        ->patchJson("/api/v1/admin/customers/{$c->id}", ['name' => 'X Y'], ['If-Unmodified-Since-Version' => '7'])
        ->assertConflict()
        ->assertExactJson(['message' => 'This record was changed by someone else. Reload it and try again.', 'currentVersion' => 1]);

    $this->actingAs($staff, 'staff')
        ->patchJson("/api/v1/admin/customers/{$c->id}", ['name' => 'X Y'], ['If-Unmodified-Since-Version' => 'abc'])
        ->assertStatus(400);
});

it('refuses edits of merged customers, the merged status, and a phone used elsewhere', function () {
    $target = customersMake();
    $merged = customersMake(['status' => 'merged', 'merged_into_id' => $target->id]);
    $other = customersMake(['name' => 'Rahul Nair', 'phone' => '+919812345678']);
    $staff = staffUser();

    $this->actingAs($staff, 'staff')->patchJson("/api/v1/admin/customers/{$merged->id}", ['name' => 'New name'])
        ->assertConflict()->assertExactJson(['message' => 'This record was merged into another customer.']);

    $this->actingAs($staff, 'staff')->patchJson("/api/v1/admin/customers/{$target->id}", ['status' => 'merged'])
        ->assertUnprocessable()->assertJsonPath('errors.status', ['Choose lead, active or inactive']);

    $this->actingAs($staff, 'staff')->patchJson("/api/v1/admin/customers/{$target->id}", ['phone' => '9812345678'])
        ->assertConflict()->assertJson(['message' => "Rahul Nair ({$other->reference}) already uses this phone number."]);

    $this->actingAs($staff, 'staff')->patchJson("/api/v1/admin/customers/{$target->id}", ['name' => ''])
        ->assertUnprocessable()->assertJsonPath('errors.name', ['Name is required']);
});

it('keeps the app link when staff change the phone of a linked customer', function () {
    $session = customerSignIn('9876543210');
    $c = customersMake(['phone' => '+919876543210', 'account_id' => $session['customer']['id']]);

    $this->actingAs(staffUser(), 'staff')
        ->patchJson("/api/v1/admin/customers/{$c->id}", ['phone' => '9812345678'])
        ->assertOk()
        ->assertJsonPath('data.appLinked', true);

    expect($c->refresh()->account_id)->toBe($session['customer']['id']);
});

it('updates, keeps and removes addresses by id', function () {
    $c = customersMake();
    $keep = $c->addresses()->create(['label' => 'Home', 'line1' => 'Old line', 'city' => 'Kochi', 'state' => 'Kerala', 'sort_order' => 0]);
    $drop = $c->addresses()->create(['label' => 'Work', 'line1' => 'Office', 'city' => 'Kochi', 'state' => 'Kerala', 'sort_order' => 1]);

    $data = $this->actingAs(staffUser(), 'staff')
        ->patchJson("/api/v1/admin/customers/{$c->id}", ['addresses' => [
            ['id' => $keep->id, 'label' => 'Home', 'line1' => 'New line', 'city' => 'Kochi', 'state' => 'Kerala'],
            ['label' => 'Parents', 'line1' => 'Temple Road', 'city' => 'Thrissur', 'state' => 'Kerala'],
        ]])
        ->assertOk()
        ->json('data.addresses');

    expect($data)->toHaveCount(2)
        ->and($data[0]['id'])->toBe($keep->id)
        ->and($data[0]['line1'])->toBe('New line')
        ->and($data[1]['label'])->toBe('Parents')
        ->and($c->addresses()->whereKey($drop->id)->exists())->toBeFalse();

    $this->actingAs(staffUser(), 'staff')
        ->patchJson("/api/v1/admin/customers/{$c->id}", ['addresses' => [['label' => 'X', 'line1' => '', 'city' => 'Kochi']]])
        ->assertUnprocessable()
        ->assertJsonPath('errors', ['addresses.0.line1' => ['This field is required']]);
});

// ------------------------------------------------------------------ assign and notes

it('assigns an executive and audits the names', function () {
    $c = customersMake();
    $exec = staffUser(['customer_care']);

    $this->actingAs(staffUser(), 'staff')
        ->postJson("/api/v1/admin/customers/{$c->id}/assign", ['executiveId' => $exec->id])
        ->assertNoContent();

    expect($c->refresh()->assigned_executive_id)->toBe($exec->id);
    $log = AuditLog::query()->where('action', 'customer.assigned')->sole();
    expect($log->before)->toBe(['executive' => null])->and($log->after)->toBe(['executive' => $exec->name]);
});

it('refuses to assign an inactive or partner user', function () {
    $c = customersMake();

    $this->actingAs(staffUser(), 'staff')
        ->postJson("/api/v1/admin/customers/{$c->id}/assign", ['executiveId' => partnerUser()->id])
        ->assertUnprocessable()
        ->assertJson(['message' => 'Choose an active internal user.']);

    $this->actingAs(customersStaffWith(['customers.view', 'events.view.all']), 'staff')
        ->postJson("/api/v1/admin/customers/{$c->id}/assign", ['executiveId' => staffUser()->id])
        ->assertForbidden();
});

it('adds an internal note visible on the detail', function () {
    $exec = customersStaffWith(['customers.view', 'events.view.assigned']);
    $c = customersMake(['assigned_executive_id' => $exec->id, 'last_interaction_at' => now()->subDay()]);

    $this->actingAs($exec, 'staff')
        ->postJson("/api/v1/admin/customers/{$c->id}/notes", ['text' => '  Prefers calls after 6 pm  '])
        ->assertNoContent();

    $notes = $this->actingAs($exec, 'staff')->getJson("/api/v1/admin/customers/{$c->id}")->json('data.customer.internalNotes');
    expect($notes)->toHaveCount(1)
        ->and($notes[0])->toMatchArray(['text' => 'Prefers calls after 6 pm', 'authorId' => $exec->id, 'authorName' => $exec->name])
        ->and($c->refresh()->last_interaction_at->isToday())->toBeTrue()
        ->and($c->version)->toBe(1);
});

it('refuses blank notes and notes on customers the caller cannot see', function () {
    $exec = customersStaffWith(['customers.view', 'events.view.assigned']);
    $mine = customersMake(['assigned_executive_id' => $exec->id]);
    $other = customersMake();

    $this->actingAs($exec, 'staff')->postJson("/api/v1/admin/customers/{$mine->id}/notes", ['text' => '   '])
        ->assertUnprocessable()->assertJson(['message' => 'Note cannot be empty.']);
    $this->actingAs($exec, 'staff')->postJson("/api/v1/admin/customers/{$other->id}/notes", ['text' => 'Hi'])
        ->assertNotFound();
});

// ------------------------------------------------------------------ duplicates

it('finds duplicates by phone, email or name and masks them without contact permission', function () {
    $a = customersMake(['name' => 'Anita Menon', 'phone' => '+919876543210']);
    $b = customersMake(['name' => 'B Person', 'email' => 'b@example.com']);
    customersMake(['name' => 'Anu']);

    $ids = fn (array $body, $user = null) => collect($this->actingAs($user ?? staffUser(), 'staff')
        ->postJson('/api/v1/admin/customers/duplicates', $body)->assertOk()->json('data'))->pluck('id')->all();

    expect($ids(['phone' => '98765 43210']))->toBe([$a->id])
        ->and($ids(['email' => 'B@EXAMPLE.COM']))->toBe([$b->id])
        ->and($ids(['name' => 'ANITA MENON']))->toBe([$a->id])
        ->and($ids(['name' => 'anu']))->toBe([])
        ->and($ids([]))->toBe([]);

    $row = $this->actingAs(customersStaffWith(['customers.view', 'events.view.all']), 'staff')
        ->postJson('/api/v1/admin/customers/duplicates', ['phone' => '9876543210'])->json('data.0');
    expect($row['phone'])->toBe('•••••• 3210');

    // Visibility applies: a restricted user sees no one here.
    expect($ids(['phone' => '9876543210'], customersStaffWith(['customers.view'])))->toBe([]);
});
