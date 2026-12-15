<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Actions\ResetUserMfa;
use App\Modules\Identity\Actions\SendPasswordReset;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Mail\InvitationMail;
use App\Modules\Identity\Mail\PasswordResetMail;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserInvitation;
use App\Modules\Identity\Support\Totp;
use App\Modules\Identity\Support\UserAdminRules;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
});

/** Captures the raw token from the invitation email. */
function identityInviteToken(string $email): string
{
    $token = null;
    Mail::assertSent(InvitationMail::class, function (InvitationMail $m) use ($email, &$token): bool {
        if ($m->hasTo($email)) {
            $token = substr($m->link, strrpos($m->link, '/') + 1);
        }

        return $m->hasTo($email);
    });

    return (string) $token;
}

function identityResetToken(string $email): string
{
    $token = null;
    Mail::assertSent(PasswordResetMail::class, function (PasswordResetMail $m) use ($email, &$token): bool {
        if ($m->hasTo($email)) {
            parse_str((string) parse_url($m->link, PHP_URL_QUERY), $q);
            $token = $q['token'] ?? null;
        }

        return $m->hasTo($email);
    });

    return (string) $token;
}

/** Real console sign-in for an enrolled staff user. */
function identitySignInStaff(User $user, string $secret): void
{
    $challenge = test()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])->assertOk()->json('data.challengeId');
    test()->postJson('/api/v1/auth/mfa/verify', ['challengeId' => $challenge, 'code' => (new Totp)->currentCode($secret)])->assertOk();
}

// ------------------------------------------------------------------ list + staff

it('lists users with permissionsCount, filters and pagination (users.manage)', function () {
    $admin = staffUser(['super_admin']);
    $care = staffUser(['customer_care']);
    $care->forceFill(['name' => 'Zara Care'])->save();
    $care->syncExtraPermissions(['events.export']);
    partnerUser();

    $this->actingAs($admin, 'staff');
    $res = $this->getJson('/api/v1/admin/users?workspace=internal&search=zara')->assertOk();
    expect($res->json('data'))->toHaveCount(1)
        ->and($res->json('data.0'))->toMatchArray(['id' => $care->id, 'roles' => ['customer_care'], 'extraPermissions' => ['events.export'], 'status' => 'active', 'workspace' => 'internal', 'permissionsCount' => 17])
        ->and($res->json('meta'))->toMatchArray(['currentPage' => 1, 'total' => 1]);

    expect($this->getJson('/api/v1/admin/users?workspace=partner')->json('meta.total'))->toBe(1)
        ->and($this->getJson('/api/v1/admin/users?status=suspended')->json('meta.total'))->toBe(0);

    forgetGuards();
    $this->actingAs($care, 'staff')->getJson('/api/v1/admin/users')->assertForbidden();
});

it('returns the staff picker to any staff user', function () {
    $a = staffUser(['customer_care']);
    $a->forceFill(['name' => 'Aaron', 'title' => 'Care lead'])->save();
    staffUser(['customer_care'], UserStatus::Suspended);
    partnerUser();

    $rows = $this->actingAs($a, 'staff')->getJson('/api/v1/admin/staff')->assertOk()->json('data');
    expect($rows)->toHaveCount(1)->and($rows[0])->toBe(['id' => $a->id, 'name' => 'Aaron', 'avatarColor' => $a->avatar_color, 'title' => 'Care lead', 'roles' => ['customer_care']]);
});

// ------------------------------------------------------------------ invitations

it('invites a staff user and lets them accept with a password', function () {
    $admin = staffUser(['super_admin']);
    $res = $this->actingAs($admin, 'staff')->postJson('/api/v1/admin/users/invitations', [
        'name' => ' Priya ', 'email' => 'Priya@CatApp.test', 'roles' => ['customer_care'], 'extraPermissions' => ['events.export'], 'title' => 'Care',
    ])->assertCreated();
    expect($res->json('data.user'))->toMatchArray(['name' => 'Priya', 'email' => 'priya@catapp.test', 'status' => 'invited', 'roles' => ['customer_care'], 'extraPermissions' => ['events.export'], 'title' => 'Care'])
        ->and($res->json('data'))->not->toHaveKey('devInviteToken');

    $user = User::query()->where('email', 'priya@catapp.test')->firstOrFail();
    expect($user->invited_by)->toBe($admin->id);
    $invitation = UserInvitation::query()->where('user_id', $user->id)->firstOrFail();
    $token = identityInviteToken('priya@catapp.test');
    expect(strlen($token))->toBeGreaterThanOrEqual(40)
        ->and($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and($invitation->expires_at->diffInHours(Carbon::now(), true))->toBeGreaterThan(71.9);
    expect(AuditLog::query()->where('action', 'user.invited')->value('after'))->toEqual(['roles' => ['customer_care'], 'extraPermissions' => ['events.export']]);

    forgetGuards();
    $this->getJson("/api/v1/public/auth/invitations/{$token}")->assertOk()
        ->assertExactJson(['data' => ['email' => 'priya@catapp.test', 'name' => 'Priya', 'roles' => ['Customer Care Executive']]]);
    $this->postJson("/api/v1/public/auth/invitations/{$token}/accept", ['password' => 'short'])
        ->assertUnprocessable()->assertJsonPath('message', 'Use at least 8 characters.')->assertJsonPath('errors.password', ['Too short']);
    $this->postJson("/api/v1/public/auth/invitations/{$token}/accept", ['password' => 'a-good-password', 'name' => 'Priya Menon'])->assertNoContent();

    $user->refresh();
    expect($user->status)->toBe(UserStatus::Active)->and($user->name)->toBe('Priya Menon');
    expect(AuditLog::query()->where('action', 'user.invitation_accepted')->value('actor_id'))->toBe($user->id);

    // Used links are gone; the new password signs in (MFA enrolment follows).
    $this->getJson("/api/v1/public/auth/invitations/{$token}")->assertStatus(410)
        ->assertJsonPath('message', 'This invitation has expired. Ask your administrator to send a new one.');
    $this->postJson("/api/v1/public/auth/invitations/{$token}/accept", ['password' => 'a-good-password'])->assertStatus(410)
        ->assertJsonPath('message', 'This invitation has expired.');
    $this->postJson('/api/v1/auth/login', ['email' => 'priya@catapp.test', 'password' => 'a-good-password'])->assertOk()
        ->assertJsonStructure(['data' => ['mfaEnrollment']]);
});

it('expires invitations after 72 hours', function () {
    $this->actingAs(staffUser(), 'staff')->postJson('/api/v1/admin/users/invitations', ['name' => 'Old', 'email' => 'old@catapp.test', 'roles' => ['accounts']])->assertCreated();
    $token = identityInviteToken('old@catapp.test');

    $this->travel(73)->hours();
    $this->getJson("/api/v1/public/auth/invitations/{$token}")->assertStatus(410);
    $this->postJson("/api/v1/public/auth/invitations/{$token}/accept", ['password' => 'a-good-password'])->assertStatus(410);
    $this->getJson('/api/v1/public/auth/invitations/not-a-token')->assertStatus(410);
});

it('applies the invitation rules', function (array $body, int $status, string $message) {
    staffUser()->forceFill(['email' => 'taken@catapp.test'])->save();
    $this->actingAs(staffUser(['super_admin']), 'staff')
        ->postJson('/api/v1/admin/users/invitations', [...['name' => 'N', 'email' => 'n@catapp.test', 'roles' => ['accounts']], ...$body])
        ->assertStatus($status)->assertJsonPath('message', $message);
})->with([
    'blank name' => [['name' => ' '], 422, 'Name is required.'],
    'bad email' => [['email' => 'nope'], 422, 'Enter a valid email.'],
    'taken email' => [['email' => 'TAKEN@catapp.test'], 409, 'A user with this email already exists.'],
    'no roles' => [['roles' => []], 422, 'Choose at least one role.'],
    'partner role' => [['roles' => ['service_partner']], 422, 'Partner users are created through partner onboarding.'],
    'unknown role' => [['roles' => ['wizard']], 422, 'Unknown role.'],
    'partner permission' => [['extraPermissions' => ['partner.portal']], 422, 'These extra permissions cannot be granted.'],
    'unknown permission' => [['extraPermissions' => ['launch.missiles']], 422, 'These extra permissions cannot be granted.'],
]);

it('lets only a super admin invite a super admin', function () {
    $manager = staffUser(['customer_care']);
    $manager->syncExtraPermissions(['users.manage']);

    $this->actingAs($manager, 'staff')->postJson('/api/v1/admin/users/invitations', ['name' => 'X', 'email' => 'x@catapp.test', 'roles' => ['super_admin']])
        ->assertForbidden()->assertJsonPath('message', 'Only a super admin can invite another super admin.');
});

it('resends an invitation, replacing the old link', function () {
    $admin = staffUser();
    $this->actingAs($admin, 'staff')->postJson('/api/v1/admin/users/invitations', ['name' => 'R', 'email' => 'r@catapp.test', 'roles' => ['accounts']])->assertCreated();
    $first = identityInviteToken('r@catapp.test');
    $user = User::query()->where('email', 'r@catapp.test')->firstOrFail();

    Mail::fake();
    $this->postJson("/api/v1/admin/users/{$user->id}/invitations")->assertNoContent();
    $second = identityInviteToken('r@catapp.test');
    expect($second)->not->toBe($first)->and(UserInvitation::query()->where('user_id', $user->id)->count())->toBe(1);

    $this->getJson("/api/v1/public/auth/invitations/{$first}")->assertStatus(410);
    $this->getJson("/api/v1/public/auth/invitations/{$second}")->assertOk();
    $this->postJson("/api/v1/admin/users/{$admin->id}/invitations")->assertStatus(409);
});

// ------------------------------------------------------------------ update

it('updates roles, extras, name and title with the super-admin guards', function () {
    $admin = staffUser(['super_admin']);
    $user = staffUser(['customer_care']);
    $this->actingAs($admin, 'staff');

    $this->patchJson("/api/v1/admin/users/{$user->id}", ['roles' => ['operations_manager'], 'extraPermissions' => ['commissions.manage'], 'title' => 'Ops'], ['If-Unmodified-Since-Version' => '1'])
        ->assertOk()
        ->assertJsonPath('data.roles', ['operations_manager'])
        ->assertJsonPath('data.extraPermissions', ['commissions.manage'])
        ->assertJsonPath('data.title', 'Ops')
        ->assertJsonPath('data.version', 2);
    expect(AuditLog::query()->where('action', 'user.permissions_changed')->value('after'))
        ->toMatchArray(['roles' => ['operations_manager'], 'extraPermissions' => ['commissions.manage'], 'title' => 'Ops']);
    $this->patchJson("/api/v1/admin/users/{$user->id}", ['title' => 'x'], ['If-Unmodified-Since-Version' => '1'])->assertStatus(409);

    $this->patchJson("/api/v1/admin/users/{$admin->id}", ['roles' => ['accounts']])->assertStatus(409)->assertJsonPath('message', 'You cannot remove your own Super Admin role.');
    $this->patchJson("/api/v1/admin/users/{$user->id}", ['roles' => ['service_partner']])->assertUnprocessable();
    $this->patchJson("/api/v1/admin/users/{$user->id}", ['extraPermissions' => ['partner.portal']])->assertUnprocessable();

    $partner = partnerUser();
    $this->patchJson("/api/v1/admin/users/{$partner->id}", ['roles' => ['service_partner', 'accounts']])
        ->assertUnprocessable()->assertJsonPath('message', 'Partner accounts can only hold the Service Partner role.');

    // A users.manage holder without super_admin cannot grant it.
    $manager = staffUser(['customer_care']);
    $manager->syncExtraPermissions(['users.manage']);
    forgetGuards();
    $this->actingAs($manager, 'staff')->patchJson("/api/v1/admin/users/{$user->id}", ['roles' => ['super_admin']])
        ->assertForbidden()->assertJsonPath('message', 'Only a super admin can grant Super Admin.');
});

it('lets a super admin demote another super admin', function () {
    $a = staffUser(['super_admin']);
    $b = staffUser(['super_admin']);
    $this->actingAs($a, 'staff')->patchJson("/api/v1/admin/users/{$b->id}", ['roles' => ['accounts']])->assertOk()->assertJsonPath('data.roles', ['accounts']);
    expect(UserAdminRules::otherActiveSuperAdmins($b->id))->toBe(1);
});

// ------------------------------------------------------------------ status

it('suspends and reactivates users with a reason and ends their sessions', function () {
    [$target, $secret] = enrolledStaff(['customer_care']);
    identitySignInStaff($target, $secret);
    $this->getJson('/api/v1/auth/me')->assertOk();
    forgetGuards();

    $admin = staffUser();
    $call = fn (string $id, array $body) => $this->actingAs($admin, 'staff')->postJson("/api/v1/admin/users/{$id}/status", $body);

    $call($admin->id, ['status' => 'suspended', 'reason' => 'x'])->assertStatus(409)->assertJsonPath('message', 'You cannot suspend yourself.');
    $call($target->id, ['status' => 'suspended', 'reason' => ' '])->assertUnprocessable()->assertJsonPath('message', 'A reason is required.');
    $call($target->id, ['status' => 'invited', 'reason' => 'x'])->assertUnprocessable();
    $call($target->id, ['status' => 'suspended', 'reason' => 'Left the company'])->assertOk()->assertJsonPath('data.status', 'suspended');
    expect(AuditLog::query()->where('action', 'user.suspended')->value('reason'))->toBe('Left the company');

    $this->app['auth']->guard('staff')->logout();
    forgetGuards();
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();

    $call($target->id, ['status' => 'active', 'reason' => 'Back'])->assertOk()->assertJsonPath('data.status', 'active');
    expect(AuditLog::query()->where('action', 'user.reactivated')->exists())->toBeTrue();

    $invited = staffUser(status: UserStatus::Invited);
    $call($invited->id, ['status' => 'active', 'reason' => 'x'])->assertStatus(409)->assertJsonPath('message', 'This user has not accepted the invitation yet.');
});

it('lets only a super admin act on a super admin account', function () {
    $super = staffUser(['super_admin']);
    $manager = staffUser(['customer_care']);
    $manager->syncExtraPermissions(['users.manage']);

    $this->actingAs($manager, 'staff');
    $this->postJson("/api/v1/admin/users/{$super->id}/status", ['status' => 'suspended', 'reason' => 'x'])->assertForbidden();
    $this->postJson("/api/v1/admin/users/{$super->id}/mfa-reset", ['reason' => 'x'])->assertForbidden();
    $this->postJson("/api/v1/admin/users/{$super->id}/password-reset")->assertForbidden();
});

// ------------------------------------------------------------------ password reset

it('sends an admin-triggered reset and the reset revokes sessions', function () {
    [$target, $secret] = enrolledStaff(['customer_care']);
    identitySignInStaff($target, $secret);
    $this->getJson('/api/v1/auth/me')->assertOk();
    $generation = $target->refresh()->session_generation;

    // Admin (separate guard) sends the reset.
    $admin = staffUser();
    $this->app['auth']->guard('staff')->setUser($admin);
    app(SendPasswordReset::class)($admin, $target);
    expect(AuditLog::query()->where('action', 'user.password_reset_sent')->exists())->toBeTrue();
    $token = identityResetToken($target->email);
    forgetGuards();

    $this->postJson('/api/v1/public/auth/password/reset', ['token' => $token, 'password' => 'short'])
        ->assertUnprocessable()->assertJsonPath('message', 'Use at least 8 characters.')->assertJsonPath('errors.password', ['Too short']);
    $this->postJson('/api/v1/public/auth/password/reset', ['token' => $token, 'password' => 'brand-new-password'])->assertNoContent();

    expect($target->refresh()->session_generation)->toBe($generation + 1)
        ->and(DB::table('password_reset_tokens')->where('email', $target->email)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'user.password_reset')->value('actor_id'))->toBe($target->id);

    // The old session is over; the token cannot be reused; the new password works.
    forgetGuards();
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    $this->postJson('/api/v1/public/auth/password/reset', ['token' => $token, 'password' => 'brand-new-password'])
        ->assertStatus(410)->assertJsonPath('message', 'This reset link has expired. Request a new one.');
    $this->postJson('/api/v1/auth/login', ['email' => $target->email, 'password' => 'brand-new-password'])->assertOk();
});

it('answers the admin reset with 204, refuses invited users', function () {
    $admin = staffUser();
    $user = staffUser(['accounts']);
    $this->actingAs($admin, 'staff')->postJson("/api/v1/admin/users/{$user->id}/password-reset")->assertNoContent();
    Mail::assertSent(PasswordResetMail::class, fn ($m) => $m->hasTo($user->email) && str_starts_with($m->link, config('console.url').'/reset-password?token='));

    $invited = staffUser(status: UserStatus::Invited);
    $this->postJson("/api/v1/admin/users/{$invited->id}/password-reset")->assertStatus(409);
    $this->postJson('/api/v1/admin/users/01JZZZZZZZZZZZZZZZZZZZZZZZ/password-reset')->assertNotFound();
});

it('never reveals whether an email exists on forgot password', function () {
    $user = staffUser();
    $suspended = staffUser(status: UserStatus::Suspended);

    foreach ([$user->email, 'nobody@catapp.test', $suspended->email, ''] as $email) {
        $this->postJson('/api/v1/public/auth/password/forgot', ['email' => $email])->assertOk()->assertExactJson(['data' => []]);
    }
    Mail::assertSentCount(1);
    Mail::assertSent(PasswordResetMail::class, fn ($m) => $m->hasTo($user->email));
});

it('expires reset tokens after 60 minutes and throttles forgot per email', function () {
    $user = staffUser();
    $this->postJson('/api/v1/public/auth/password/forgot', ['email' => $user->email])->assertOk();
    $token = identityResetToken($user->email);

    $this->travel(61)->minutes();
    $this->postJson('/api/v1/public/auth/password/reset', ['token' => $token, 'password' => 'brand-new-password'])->assertStatus(410);

    // 3 per hour per email (the first request above is more than an hour old).
    foreach (range(1, 3) as $_) {
        $this->postJson('/api/v1/public/auth/password/forgot', ['email' => strtoupper($user->email)])->assertOk();
    }
    $this->postJson('/api/v1/public/auth/password/forgot', ['email' => $user->email])->assertStatus(429);
});

// ------------------------------------------------------------------ MFA reset

it('resets MFA so the user enrols again, and ends their sessions', function () {
    [$target, $secret] = enrolledStaff(['customer_care']);
    identitySignInStaff($target, $secret);
    $this->getJson('/api/v1/auth/me')->assertOk();

    $admin = staffUser();
    $this->app['auth']->guard('staff')->setUser($admin);
    expect(fn () => app(ResetUserMfa::class)($admin, $admin, 'x'))
        ->toThrow(HttpResponseException::class);
    app(ResetUserMfa::class)($admin, $target, 'Lost phone');
    forgetGuards();

    $target->refresh();
    expect($target->mfa_secret)->toBeNull()->and($target->mfa_confirmed_at)->toBeNull()->and($target->mfa_last_timestep)->toBeNull();
    expect(AuditLog::query()->where('action', 'user.mfa_reset')->value('reason'))->toBe('Lost phone');

    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    $this->postJson('/api/v1/auth/login', ['email' => $target->email, 'password' => 'correct-horse-battery'])
        ->assertOk()->assertJsonStructure(['data' => ['mfaEnrollment' => ['secret', 'otpauthUri']]]);
});

it('validates the MFA reset request', function () {
    $admin = staffUser();
    $user = staffUser(['accounts']);
    $this->actingAs($admin, 'staff');

    $this->postJson("/api/v1/admin/users/{$admin->id}/mfa-reset", ['reason' => 'x'])->assertStatus(409)
        ->assertJsonPath('message', 'Use your own security settings to change MFA.');
    $this->postJson("/api/v1/admin/users/{$user->id}/mfa-reset", ['reason' => ''])->assertUnprocessable()->assertJsonPath('message', 'A reason is required.');
    $this->postJson("/api/v1/admin/users/{$user->id}/mfa-reset", ['reason' => 'Lost phone'])->assertNoContent();
});

// ------------------------------------------------------------------ roles

it('saves a role with the mock rules', function () {
    $this->actingAs(staffUser(), 'staff');
    $put = fn (string $key, array $body, array $headers = []) => $this->putJson("/api/v1/admin/roles/{$key}", $body, $headers);

    $put('nope', ['permissions' => []])->assertNotFound()->assertJsonPath('message', 'Role not found.');
    $put('accounts', ['workspace' => 'partner', 'permissions' => ['payments.view']])
        ->assertUnprocessable()->assertJsonPath('message', 'A role’s workspace cannot be changed.')->assertJsonPath('errors.workspace', ['Read-only']);
    $put('accounts', ['permissions' => ['payments.view', 'fly']])
        ->assertUnprocessable()->assertJsonPath('message', 'Unknown permission.')->assertJsonPath('errors.permissions', ['fly']);
    $put('super_admin', ['permissions' => ['payments.view']])
        ->assertStatus(409)->assertJsonPath('message', 'Super Admin must keep “Manage users, roles and permissions”.');
    $put('service_partner', ['permissions' => ['partner.portal', 'events.view.all']])
        ->assertUnprocessable()->assertJsonPath('message', 'Partner-workspace roles cannot hold internal permissions.');
    $put('accounts', ['permissions' => ['partner.portal']])
        ->assertUnprocessable()->assertJsonPath('message', 'Internal roles cannot use the partner workspace permission.');

    $role = Role::query()->where('key', 'accounts')->firstOrFail();
    $put('accounts', ['name' => 'Accounts Team', 'description' => '', 'workspace' => 'internal', 'permissions' => ['payments.view', 'invoices.view', 'payments.view']], ['If-Unmodified-Since-Version' => (string) $role->version])
        ->assertOk()
        ->assertJsonPath('data.name', 'Accounts Team')
        ->assertJsonPath('data.description', $role->description)
        ->assertJsonPath('data.permissions', ['invoices.view', 'payments.view'])
        ->assertJsonPath('data.version', $role->version + 1);
    $put('accounts', ['permissions' => ['payments.view']], ['If-Unmodified-Since-Version' => (string) $role->version])->assertStatus(409);
    expect(AuditLog::query()->where('action', 'role.permissions_changed')->value('after'))->toBe(['permissions' => ['invoices.view', 'payments.view']]);

    // Takes effect on the holder's next request.
    $holder = staffUser(['accounts']);
    forgetGuards();
    $this->actingAs($holder, 'staff')->getJson('/api/v1/auth/me')->assertJsonPath('data.permissions', ['payments.view', 'invoices.view']);
});

it('needs users.manage to save roles', function () {
    $this->actingAs(staffUser(['operations_manager']), 'staff')->putJson('/api/v1/admin/roles/accounts', ['permissions' => []])->assertForbidden();
});
