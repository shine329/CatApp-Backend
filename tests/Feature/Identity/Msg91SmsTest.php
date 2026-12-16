<?php

declare(strict_types=1);

use App\Modules\Identity\Models\OtpChallenge;
use App\Modules\Identity\Sms\Msg91SmsGateway;
use App\Modules\Identity\Sms\SmsGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function useMsg91(): void
{
    config()->set('catapp.sms.driver', 'msg91');
    config()->set('catapp.sms.msg91.auth_key', 'test-auth-key');
    config()->set('catapp.sms.msg91.templates.otp', ['id' => 'tpl-otp-1', 'vars' => ['code' => 'otp']]);
    app()->forgetInstance(SmsGateway::class);
}

it('sends the OTP through the MSG91 flow API with the DLT template', function () {
    useMsg91();
    Http::fake(['control.msg91.com/*' => Http::response(['type' => 'success', 'message' => 'abc123'])]);

    $this->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => '98765 43210'])->assertCreated();

    expect(app(SmsGateway::class))->toBeInstanceOf(Msg91SmsGateway::class);
    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        $recipient = $request['recipients'][0];

        return $request->url() === 'https://control.msg91.com/api/v5/flow'
            && $request->method() === 'POST'
            && $request->hasHeader('authkey', 'test-auth-key')
            && $request['template_id'] === 'tpl-otp-1'
            && $recipient['mobiles'] === '919876543210'
            && preg_match('/^\d{6}$/', (string) $recipient['otp']) === 1;
    });
});

it('answers 503 and lets the customer retry at once when MSG91 refuses', function () {
    useMsg91();
    Http::fake(['control.msg91.com/*' => Http::sequence()
        ->push(['type' => 'error', 'message' => 'Invalid template'], 200)
        ->push(['type' => 'success', 'message' => 'ok'])]);

    $this->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => '98765 43210'])
        ->assertStatus(503)
        ->assertHeader('Retry-After', '30');

    expect(OtpChallenge::query()->count())->toBe(0);

    // No 30-second resend wait: the failed code was dropped.
    $this->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => '98765 43210'])->assertCreated();
    expect(OtpChallenge::query()->count())->toBe(1);
});

it('answers 503 when MSG91 returns an HTTP error', function () {
    useMsg91();
    Http::fake(['control.msg91.com/*' => Http::response(['type' => 'error', 'message' => 'Unauthorized'], 401)]);

    $this->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => '98765 43210'])->assertStatus(503);
});

it('refuses to start without an auth key', function () {
    config()->set('catapp.sms.driver', 'msg91');
    config()->set('catapp.sms.msg91.auth_key', '');
    app()->forgetInstance(SmsGateway::class);

    expect(fn () => app(SmsGateway::class))->toThrow(RuntimeException::class, 'MSG91_AUTH_KEY');
});
