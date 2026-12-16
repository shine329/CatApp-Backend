<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserInvitation;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

// POST /admin/users: an active staff user with an admin-chosen starting password.

beforeEach(function () {
    Mail::fake();
});

it('adds an active staff user who can sign in with the starting password', function () {
    $admin = staffUser(['super_admin']);

    $res = $this->actingAs($admin, 'staff')->postJson('/api/v1/admin/users', [
        'name' => ' Priya ', 'email' => 'Priya@CatApp.test', 'roles' => ['customer_care'], 'title' => 'Care', 'password' => 'a-good-password',
    ])->assertCreated();

    expect($res->json('data.user'))->toMatchArray(['name' => 'Priya', 'email' => 'priya@catapp.test', 'status' => 'active', 'roles' => ['customer_care'], 'title' => 'Care'])
        ->and(json_encode($res->json()))->not->toContain('a-good-password');

    $user = User::query()->where('email', 'priya@catapp.test')->firstOrFail();
    expect(Hash::check('a-good-password', $user->password))->toBeTrue()
        ->and($user->invited_by)->toBe($admin->id)
        ->and(UserInvitation::query()->where('user_id', $user->id)->exists())->toBeFalse();
    Mail::assertNothingSent();

    $audit = AuditLog::query()->where('action', 'user.created')->where('entity_id', $user->id)->firstOrFail();
    expect($audit->after)->toEqual(['roles' => ['customer_care'], 'passwordSetBy' => 'admin'])
        ->and(json_encode($audit->toArray()))->not->toContain('a-good-password');

    // The new user signs in with that password (staff MFA still applies).
    forgetGuards();
    $this->postJson('/api/v1/auth/login', ['email' => 'priya@catapp.test', 'password' => 'a-good-password'])
        ->assertOk()->assertJsonPath('data.mfaRequired', true);
});

it('validates the password and the usual invite rules', function () {
    $admin = staffUser(['super_admin']);
    $this->actingAs($admin, 'staff');

    $this->postJson('/api/v1/admin/users', ['name' => 'A', 'email' => 'a@catapp.test', 'roles' => ['customer_care'], 'password' => 'short'])
        ->assertUnprocessable()->assertJsonPath('errors.password', ['Too short']);
    $this->postJson('/api/v1/admin/users', ['name' => 'A', 'email' => 'a@catapp.test', 'roles' => ['customer_care']])
        ->assertUnprocessable()->assertJsonPath('errors.password', ['Too short']);
    $this->postJson('/api/v1/admin/users', ['name' => 'A', 'email' => 'a@catapp.test', 'roles' => [], 'password' => 'a-good-password'])
        ->assertUnprocessable()->assertJsonPath('errors.roles', ['Required']);
    $this->postJson('/api/v1/admin/users', ['name' => 'A', 'email' => $admin->email, 'roles' => ['customer_care'], 'password' => 'a-good-password'])
        ->assertStatus(409);

    Mail::assertNothingSent();
});

it('needs users.manage, and only a super admin may add a super admin', function () {
    $care = staffUser(['customer_care']);
    $this->actingAs($care, 'staff')->postJson('/api/v1/admin/users', [
        'name' => 'X', 'email' => 'x@catapp.test', 'roles' => ['customer_care'], 'password' => 'a-good-password',
    ])->assertForbidden();

    forgetGuards();
    $ops = staffUser(['operations_manager']);
    $res = $this->actingAs($ops, 'staff')->postJson('/api/v1/admin/users', [
        'name' => 'Y', 'email' => 'y@catapp.test', 'roles' => ['super_admin'], 'password' => 'a-good-password',
    ]);
    $res->assertForbidden();
    expect(User::query()->where('email', 'y@catapp.test')->exists())->toBeFalse();
});
