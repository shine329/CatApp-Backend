<?php

declare(strict_types=1);

use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\OtpChallenge;
use App\Modules\Identity\Models\PersonalAccessToken;
use App\Shared\Security\BlindIndex;

it('signs a new customer in with a phone OTP and issues a device-bound token', function () {
    config()->set('catapp.otp.show_code', false);

    $challenge = $this->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => '98765 43210'])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['challengeId', 'expiresAt', 'resendAvailableAt']])
        ->assertJsonMissingPath('data.code')
        ->assertJsonMissingPath('data.devCode')
        ->json('data');

    expect(sms()->sent)->toHaveCount(1)
        ->and(sms()->sent[0]['to'])->toBe('+919876543210')
        ->and(sms()->lastCode())->toMatch('/^\d{6}$/');

    $data = $this->postJson('/api/v1/public/auth/otp/verify', [
        'challengeId' => $challenge['challengeId'],
        'code' => sms()->lastCode(),
        'installationId' => 'install-1',
        'platform' => 'ios',
        'appVersion' => '1.4.0',
    ])->assertOk()->json('data');

    expect($data['isNewCustomer'])->toBeTrue()
        ->and($data['token'])->toMatch('/^\d+\|catapp_/')
        ->and($data['customer']['phone'])->toBe('+919876543210')
        ->and(array_keys($data['customer']))->toBe(['id', 'phone', 'status', 'createdAt']);

    $token = PersonalAccessToken::findToken($data['token']);
    expect($token)->not->toBeNull()
        ->and($token->device_id)->not->toBeNull()
        ->and($token->expires_at->diffInDays(now()->addDays(60), true))->toBeLessThan(1);

    $device = Device::query()->findOrFail($token->device_id);
    expect($device->installation_id)->toBe('install-1')->and($device->platform)->toBe('ios');

    // Phone is encrypted at rest and found by its blind index.
    $raw = DB::table('customer_accounts')->first();
    expect($raw->phone_e164)->not->toContain('9876543210')
        ->and($raw->phone_hash)->toBe(BlindIndex::hash('+919876543210'));
});

it('recognises a returning customer and replaces the token of the same device', function () {
    $first = customerSignIn();
    $this->travel(31)->seconds();
    $second = customerSignIn();

    expect($second['isNewCustomer'])->toBeFalse()
        ->and($second['customer']['id'])->toBe($first['customer']['id'])
        ->and(CustomerAccount::query()->count())->toBe(1)
        ->and(PersonalAccessToken::findToken($first['token']))->toBeNull()
        ->and(PersonalAccessToken::findToken($second['token']))->not->toBeNull();
});

it('accepts the token on the customer surface', function () {
    $session = customerSignIn();

    $this->withToken($session['token'])
        ->postJson('/api/v1/app/devices', ['fcmToken' => 'fcm-1', 'platform' => 'android'])
        ->assertOk()
        ->assertJsonPath('data.pushEnabled', true)
        ->assertJsonPath('data.installationId', 'install-abc-123');
});

it('validates Indian mobile numbers', function (string $phone) {
    $this->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => $phone])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['phone']);
})->with(['12345', '1234567890', '98765432101', 'abcdefghij']);

it('rejects a wrong code with 422 and locks the challenge after five wrong codes', function () {
    $challengeId = $this->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => '9876543210'])->json('data.challengeId');
    $wrong = sms()->lastCode() === '000000' ? '111111' : '000000';

    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/public/auth/otp/verify', ['challengeId' => $challengeId, 'code' => $wrong])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);
    }

    // Even the right code is refused now.
    $this->postJson('/api/v1/public/auth/otp/verify', ['challengeId' => $challengeId, 'code' => sms()->lastCode()])
        ->assertStatus(429);
    expect(CustomerAccount::query()->count())->toBe(0);
});

it('expires a code after five minutes (410)', function () {
    $challengeId = $this->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => '9876543210'])->json('data.challengeId');
    $this->travel(301)->seconds();

    $this->postJson('/api/v1/public/auth/otp/verify', ['challengeId' => $challengeId, 'code' => sms()->lastCode()])
        ->assertStatus(410);
});

it('retires the earlier code when a new one is sent', function () {
    $old = $this->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => '9876543210'])->json('data.challengeId');
    $oldCode = sms()->lastCode();
    $this->travel(31)->seconds();
    $this->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => '9876543210'])->assertCreated();

    $this->postJson('/api/v1/public/auth/otp/verify', ['challengeId' => $old, 'code' => $oldCode])->assertStatus(410);
});

it('does not accept a code twice', function () {
    $challengeId = $this->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => '9876543210'])->json('data.challengeId');
    $this->postJson('/api/v1/public/auth/otp/verify', ['challengeId' => $challengeId, 'code' => sms()->lastCode()])->assertOk();
    $this->postJson('/api/v1/public/auth/otp/verify', ['challengeId' => $challengeId, 'code' => sms()->lastCode()])->assertStatus(410);
});

it('returns 404 for an unknown challenge', function () {
    $this->postJson('/api/v1/public/auth/otp/verify', ['challengeId' => '01JXXXXXXXXXXXXXXXXXXXXXXX', 'code' => '123456'])
        ->assertNotFound();
});

it('stores only a hash of the code', function () {
    $this->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => '9876543210']);
    $row = OtpChallenge::query()->firstOrFail();
    expect($row->code_hash)->not->toBe(sms()->lastCode())->and(strlen($row->code_hash))->toBe(64);
});

it('logs the customer out by deleting the current token', function () {
    $session = customerSignIn();
    $this->withToken($session['token'])->postJson('/api/v1/app/auth/logout')->assertNoContent();
    forgetGuards();

    expect(PersonalAccessToken::findToken($session['token']))->toBeNull();
    $this->withToken($session['token'])->postJson('/api/v1/app/devices', ['fcmToken' => 'x', 'platform' => 'android'])->assertUnauthorized();
});

it('slides the token expiry forward on use', function () {
    $session = customerSignIn();
    $this->travel(30)->days();

    $this->withToken($session['token'])->postJson('/api/v1/app/devices', ['fcmToken' => 'fcm-2', 'platform' => 'android'])->assertOk();

    $token = PersonalAccessToken::findToken($session['token']);
    expect($token->expires_at->greaterThan(now()->addDays(59)))->toBeTrue();
});

it('refuses an expired token', function () {
    $session = customerSignIn();
    $this->travel(61)->days();

    $this->withToken($session['token'])->postJson('/api/v1/app/devices', ['fcmToken' => 'x', 'platform' => 'android'])->assertUnauthorized();
});
