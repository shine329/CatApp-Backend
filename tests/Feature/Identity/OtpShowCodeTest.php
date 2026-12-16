<?php

declare(strict_types=1);
use Illuminate\Testing\TestResponse;

function askForOtp(): TestResponse
{
    return test()->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => '98765 43210']);
}

it('returns the code as devCode on a test server that asks for it', function () {
    config()->set('catapp.otp.show_code', true);
    config()->set('catapp.sms.driver', 'log');

    $code = askForOtp()->assertCreated()->json('data.devCode');

    expect($code)->toMatch('/^\d{6}$/')->toBe(sms()->lastCode());
});

it('signs in with the returned devCode', function () {
    config()->set('catapp.otp.show_code', true);
    config()->set('catapp.sms.driver', 'log');

    $data = askForOtp()->json('data');

    $this->postJson('/api/v1/public/auth/otp/verify', [
        'challengeId' => $data['challengeId'],
        'code' => $data['devCode'],
    ])->assertOk();
});

it('never returns the code by default', function () {
    config()->set('catapp.sms.driver', 'log');

    askForOtp()->assertCreated()->assertJsonMissingPath('data.devCode');
});

it('never returns the code with a real SMS driver', function () {
    config()->set('catapp.otp.show_code', true);
    config()->set('catapp.sms.driver', 'msg91');

    askForOtp()->assertCreated()->assertJsonMissingPath('data.devCode');
});

it('never returns the code in production', function () {
    config()->set('catapp.otp.show_code', true);
    config()->set('catapp.sms.driver', 'log');
    app()->detectEnvironment(fn () => 'production');

    askForOtp()->assertCreated()->assertJsonMissingPath('data.devCode');
});
