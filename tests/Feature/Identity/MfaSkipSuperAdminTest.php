<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Domain\UserStatus;
use Illuminate\Testing\TestResponse;

// MFA_SKIP_SUPER_ADMIN (config catapp.mfa.skip_super_admin): opt-in, off by default.

function mfaSkipLogin(string $email): TestResponse
{
    return test()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'correct-horse-battery']);
}

it('still asks a super admin for a code when the setting is off (the default)', function () {
    expect(config('catapp.mfa.skip_super_admin'))->toBeFalse();
    $user = staffUser(['super_admin']);

    mfaSkipLogin($user->email)->assertOk()->assertJsonPath('data.mfaRequired', true);
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
});

it('signs a non-enrolled super admin in without a code when the setting is on, and audits it', function () {
    config(['catapp.mfa.skip_super_admin' => true]);
    $user = staffUser(['super_admin']);

    mfaSkipLogin($user->email)
        ->assertOk()
        ->assertJsonPath('data.mfaRequired', false)
        ->assertJsonMissingPath('data.challengeId')
        ->assertJsonMissingPath('data.mfaEnrollment');

    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.user.email', $user->email);
    expect($user->refresh()->mfa_secret)->toBeNull();
    expect(AuditLog::query()->where('action', 'auth.mfa_skipped')->where('entity_id', $user->id)->exists())->toBeTrue();
});

it('keeps asking other staff for a code when the setting is on', function () {
    config(['catapp.mfa.skip_super_admin' => true]);
    $user = staffUser(['operations_manager']);

    mfaSkipLogin($user->email)->assertOk()->assertJsonPath('data.mfaRequired', true);
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
});

it('signs a non-enrolled executive (customer care) in without a code when the setting is on', function () {
    config(['catapp.mfa.skip_super_admin' => true]);
    $user = staffUser(['customer_care']);

    mfaSkipLogin($user->email)->assertOk()->assertJsonPath('data.mfaRequired', false);
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.user.email', $user->email);
});

it('still asks an executive who also holds another staff role for a code', function () {
    config(['catapp.mfa.skip_super_admin' => true]);
    $user = staffUser(['customer_care', 'accounts']);

    mfaSkipLogin($user->email)->assertOk()->assertJsonPath('data.mfaRequired', true);
});

it('still asks an executive for a code when the setting is off', function () {
    $user = staffUser(['customer_care']);

    mfaSkipLogin($user->email)->assertOk()->assertJsonPath('data.mfaRequired', true);
});

it('asks an enrolled super admin for their code even when the setting is on', function () {
    config(['catapp.mfa.skip_super_admin' => true]);
    [$user] = enrolledStaff(['super_admin']);

    mfaSkipLogin($user->email)
        ->assertOk()
        ->assertJsonPath('data.mfaRequired', true)
        ->assertJsonMissingPath('data.mfaEnrollment');
});

it('still refuses a wrong password and a suspended super admin when the setting is on', function () {
    config(['catapp.mfa.skip_super_admin' => true]);
    $user = staffUser(['super_admin']);

    $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong-password'])->assertUnauthorized();

    $suspended = staffUser(['super_admin'], UserStatus::Suspended);
    mfaSkipLogin($suspended->email)->assertForbidden();
});
