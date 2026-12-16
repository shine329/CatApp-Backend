<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

// DELETE /admin/users/{id} { reason }: removes an internal staff account.

it('deletes a staff user, records the reason and frees the email', function () {
    $admin = staffUser(['super_admin']);
    $care = staffUser(['customer_care']);

    $this->actingAs($admin, 'staff')->deleteJson("/api/v1/admin/users/{$care->id}", ['reason' => 'Left the company'])
        ->assertNoContent();

    expect(User::query()->whereKey($care->id)->exists())->toBeFalse()
        ->and(DB::table('user_roles')->where('user_id', $care->id)->exists())->toBeFalse();
    $audit = AuditLog::query()->where('action', 'user.deleted')->where('entity_id', $care->id)->firstOrFail();
    expect($audit->reason)->toBe('Left the company')
        ->and($audit->before)->toMatchArray(['email' => $care->email, 'roles' => ['customer_care']]);

    // The same email can be added again.
    $this->postJson('/api/v1/admin/users', ['name' => 'Back', 'email' => $care->email, 'roles' => ['customer_care'], 'password' => 'a-good-password'])
        ->assertCreated();
});

it('needs a reason and refuses deleting yourself', function () {
    $admin = staffUser(['super_admin']);
    $care = staffUser(['customer_care']);
    $this->actingAs($admin, 'staff');

    $this->deleteJson("/api/v1/admin/users/{$care->id}")->assertUnprocessable()->assertJsonPath('errors.reason', ['Required']);
    $this->deleteJson("/api/v1/admin/users/{$admin->id}", ['reason' => 'x'])->assertStatus(409);
    expect(User::query()->whereKey($care->id)->exists())->toBeTrue();
});

it('needs users.manage, and only a super admin may delete a super admin', function () {
    $superAdmin = staffUser(['super_admin']);
    $ops = staffUser(['operations_manager']);
    $manager = staffUser(['customer_care']);
    $manager->syncExtraPermissions(['users.manage']);

    // operations_manager has no users.manage
    $this->actingAs($ops, 'staff')->deleteJson("/api/v1/admin/users/{$manager->id}", ['reason' => 'x'])->assertForbidden();

    forgetGuards();
    $this->actingAs($manager, 'staff')->deleteJson("/api/v1/admin/users/{$superAdmin->id}", ['reason' => 'x'])->assertForbidden();
    expect(User::query()->whereKey($superAdmin->id)->exists())->toBeTrue();
});

it('refuses deleting a user linked to an event', function () {
    eventsSeed();
    $admin = staffUser(['super_admin']);
    $exec = staffUser(['customer_care']);
    eventsCreate(['submit' => false, 'assignedExecutiveId' => $exec->id], $admin);

    forgetGuards();
    $this->actingAs($admin, 'staff')->deleteJson("/api/v1/admin/users/{$exec->id}", ['reason' => 'x'])
        ->assertStatus(409)->assertJsonPath('message', 'This user created or is assigned to 1 event(s). Reassign them first, or suspend the user instead.');
    expect(User::query()->whereKey($exec->id)->exists())->toBeTrue();
});

it('refuses deleting a partner login', function () {
    $admin = staffUser(['super_admin']);
    $partner = partnerUser();

    $this->actingAs($admin, 'staff')->deleteJson("/api/v1/admin/users/{$partner->id}", ['reason' => 'x'])->assertUnprocessable();
    expect(User::query()->whereKey($partner->id)->exists())->toBeTrue();
});
