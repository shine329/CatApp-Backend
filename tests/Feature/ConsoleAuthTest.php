<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\Totp;

it('makes a new staff user enrol TOTP on first sign-in, then signs them in', function () {
    $user = staffUser(['customer_care']);

    $login = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])
        ->assertOk()
        ->assertJsonPath('data.mfaRequired', true)
        ->assertJsonStructure(['data' => ['challengeId', 'expiresAt', 'mfaEnrollment' => ['secret', 'otpauthUri']]])
        ->json('data');

    // Not signed in until the code is verified.
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();

    $code = (new Totp)->currentCode($login['mfaEnrollment']['secret']);
    $this->postJson('/api/v1/auth/mfa/verify', ['challengeId' => $login['challengeId'], 'code' => $code])
        ->assertOk()
        ->assertJsonPath('data.mfaRequired', false);

    $me = $this->getJson('/api/v1/auth/me')->assertOk()->json('data');
    expect($me['user']['email'])->toBe($user->email)
        ->and($me['user']['roles'])->toBe(['customer_care'])
        ->and($me['user']['mfaEnabled'])->toBeTrue()
        ->and($me['workspaces'])->toBe(['internal'])
        ->and($me['permissions'])->toContain('events.view.assigned')
        ->and($me['permissions'])->not->toContain('users.manage')
        ->and($me)->toHaveKey('sessionExpiresAt');

    expect($user->refresh()->mfa_confirmed_at)->not->toBeNull();
    expect(AuditLog::query()->where('action', 'auth.mfa_enrolled')->where('entity_id', $user->id)->exists())->toBeTrue();
    expect(AuditLog::query()->where('action', 'auth.login')->where('entity_id', $user->id)->exists())->toBeTrue();
});

it('asks an enrolled staff user for a code without showing the secret again', function () {
    [$user, $secret] = enrolledStaff();

    $login = $this->postJson('/api/v1/auth/login', ['email' => strtoupper($user->email), 'password' => 'correct-horse-battery'])
        ->assertOk()
        ->assertJsonPath('data.mfaRequired', true)
        ->assertJsonMissingPath('data.mfaEnrollment')
        ->json('data');

    $this->postJson('/api/v1/auth/mfa/verify', ['challengeId' => $login['challengeId'], 'code' => (new Totp)->currentCode($secret)])
        ->assertOk();
    $this->getJson('/api/v1/auth/me')->assertOk();
});

it('uses one 401 message for an unknown email and a wrong password', function () {
    $user = staffUser();

    $a = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong-password'])->assertUnauthorized()->json('message');
    $b = $this->postJson('/api/v1/auth/login', ['email' => 'nobody@catapp.test', 'password' => 'wrong-password'])->assertUnauthorized()->json('message');

    expect($a)->toBe('Email or password is incorrect.')->and($b)->toBe($a);
});

it('refuses suspended and invited users with 403', function (UserStatus $status, string $message) {
    $user = staffUser(status: $status);
    $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])
        ->assertForbidden()
        ->assertJsonPath('message', $message);
})->with([
    'suspended' => [UserStatus::Suspended, 'This account is suspended. Contact your administrator.'],
    'invited' => [UserStatus::Invited, 'Accept your invitation email to activate this account.'],
]);

it('returns 422 for a wrong MFA code and 429 after five', function () {
    [$user] = enrolledStaff();
    $challengeId = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])->json('data.challengeId');

    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/auth/mfa/verify', ['challengeId' => $challengeId, 'code' => '000000'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);
    }

    $this->postJson('/api/v1/auth/mfa/verify', ['challengeId' => $challengeId, 'code' => '000000'])
        ->assertStatus(429)
        ->assertJsonPath('message', 'Too many incorrect codes. Sign in again.');
});

it('expires an MFA challenge after five minutes (410)', function () {
    [$user, $secret] = enrolledStaff();
    $challengeId = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])->json('data.challengeId');

    $this->travel(6)->minutes();

    $this->postJson('/api/v1/auth/mfa/verify', ['challengeId' => $challengeId, 'code' => (new Totp)->currentCode($secret)])
        ->assertStatus(410);
});

it('does not accept the same TOTP code twice', function () {
    [$user, $secret] = enrolledStaff();
    $code = (new Totp)->currentCode($secret);

    $first = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])->json('data.challengeId');
    $this->postJson('/api/v1/auth/mfa/verify', ['challengeId' => $first, 'code' => $code])->assertOk();

    $second = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])->json('data.challengeId');
    $this->postJson('/api/v1/auth/mfa/verify', ['challengeId' => $second, 'code' => $code])->assertUnprocessable();
});

it('signs a partner user in without MFA when they have not turned it on', function () {
    $partner = partnerUser();

    $this->postJson('/api/v1/auth/login', ['email' => $partner->email, 'password' => 'correct-horse-battery'])
        ->assertOk()
        ->assertExactJson(['data' => ['mfaRequired' => false]]);

    $me = $this->getJson('/api/v1/auth/me')->assertOk()->json('data');
    expect($me['workspaces'])->toBe(['partner'])
        ->and($me['permissions'])->toBe(['partner.portal'])
        ->and($me['user']['partnerId'])->toBe($partner->partner_id);
});

it('gives the partner-specific message to a partner whose application is pending', function () {
    $partner = partnerUser(UserStatus::Invited);
    $this->postJson('/api/v1/auth/login', ['email' => $partner->email, 'password' => 'correct-horse-battery'])
        ->assertForbidden()
        ->assertJsonPath('message', 'Your partner application is under review. We will email you when it is approved.');
});

it('logs out and ends the session', function () {
    $partner = partnerUser();
    $this->postJson('/api/v1/auth/login', ['email' => $partner->email, 'password' => 'correct-horse-battery'])->assertOk();

    $this->postJson('/api/v1/auth/logout')->assertNoContent();
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    expect(AuditLog::query()->where('action', 'auth.logout')->count())->toBe(1);
});

it('ends the session of a user suspended after signing in', function () {
    $user = staffUser();
    $this->actingAs($user, 'staff')->getJson('/api/v1/auth/me')->assertOk();

    User::query()->whereKey($user->id)->update(['status' => UserStatus::Suspended->value]);
    $user->refresh();
    $this->actingAs($user, 'staff');

    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
});

it('rate-limits password attempts to five a minute per email and IP', function () {
    $user = staffUser();
    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'nope'])->assertUnauthorized();
    }
    $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'nope'])->assertStatus(429);
});

it('validates the login body with the Laravel error shape', function () {
    $this->postJson('/api/v1/auth/login', ['email' => 'not-an-email'])
        ->assertUnprocessable()
        ->assertJsonStructure(['message', 'errors' => ['email', 'password']]);
});
