<?php

declare(strict_types=1);

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Mail;

// Executives page support: an optional staff phone number on create / invite / edit,
// and each user's assigned-event count in GET /admin/users.

beforeEach(function () {
    Mail::fake();
});

it('stores a staff phone number on create, invite and edit', function () {
    $admin = staffUser(['super_admin']);
    $this->actingAs($admin, 'staff');

    $created = $this->postJson('/api/v1/admin/users', [
        'name' => 'Asha', 'email' => 'asha@catapp.test', 'roles' => ['customer_care'], 'password' => 'a-good-password', 'phone' => '98765 43210',
    ])->assertCreated()->assertJsonPath('data.user.phone', '+919876543210');

    $this->postJson('/api/v1/admin/users/invitations', [
        'name' => 'Ben', 'email' => 'ben@catapp.test', 'roles' => ['customer_care'], 'phone' => '+447700900123',
    ])->assertCreated()->assertJsonPath('data.user.phone', '+447700900123');

    $id = $created->json('data.user.id');
    $this->patchJson("/api/v1/admin/users/{$id}", ['phone' => '+91 91234 56789'])->assertOk()->assertJsonPath('data.phone', '+919123456789');
    $this->patchJson("/api/v1/admin/users/{$id}", ['phone' => ''])->assertOk();
    expect(User::query()->findOrFail($id)->phone)->toBeNull();
});

it('rejects a malformed phone number', function () {
    $this->actingAs(staffUser(['super_admin']), 'staff');

    $this->postJson('/api/v1/admin/users', [
        'name' => 'C', 'email' => 'c@catapp.test', 'roles' => ['customer_care'], 'password' => 'a-good-password', 'phone' => '12345',
    ])->assertUnprocessable()->assertJsonPath('errors.phone', ['Invalid']);
});

it('lists how many events each user is the assigned executive of', function () {
    eventsSeed();
    $admin = staffUser(['super_admin']);
    $exec = staffUser(['customer_care']);
    eventsCreate(['submit' => false, 'assignedExecutiveId' => $exec->id], $admin);
    eventsCreate(['submit' => false, 'assignedExecutiveId' => $exec->id], $admin);

    $rows = collect($this->actingAs($admin, 'staff')->getJson('/api/v1/admin/users?per_page=100')->assertOk()->json('data'))->keyBy('id');

    expect($rows[$exec->id]['assignedEventCount'])->toBe(2)
        ->and($rows[$admin->id]['assignedEventCount'])->toBe(0);
});
