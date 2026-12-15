<?php

declare(strict_types=1);
use Illuminate\Testing\TestResponse;

function requestOtp(string $phone = '9876543210', string $ip = '203.0.113.10'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => $phone]);
}

it('allows a new code for the same phone only after 30 seconds', function () {
    requestOtp()->assertCreated();

    requestOtp()->assertStatus(429)->assertHeader('Retry-After');

    $this->travel(31)->seconds();
    requestOtp()->assertCreated();
    expect(sms()->sent)->toHaveCount(2);
});

it('allows three codes per phone per ten minutes', function () {
    foreach (range(1, 3) as $_) {
        requestOtp()->assertCreated();
        $this->travel(31)->seconds();
    }

    requestOtp()->assertStatus(429)
        ->assertJsonPath('message', 'Too many codes requested for this number. Try again in a few minutes.');

    $this->travel(10)->minutes();
    requestOtp()->assertCreated();
});

it('allows ten codes per phone per day', function () {
    foreach (range(1, 10) as $i) {
        requestOtp()->assertCreated();
        // Three per ten minutes: spread them out.
        $this->travel(4)->minutes();
    }

    requestOtp()->assertStatus(429)
        ->assertJsonPath('message', 'Too many codes requested for this number today. Try again tomorrow.');

    $this->travel(1)->days();
    requestOtp()->assertCreated();
});

it('limits codes per IP address across phone numbers', function () {
    config(['catapp.otp.per_ip_hour' => 4]);

    foreach (['9876543210', '9876543211', '9876543212', '9876543213'] as $phone) {
        requestOtp($phone)->assertCreated();
    }

    requestOtp('9876543214')->assertStatus(429)
        ->assertJsonPath('message', 'Too many sign-in attempts from this network. Try again later.');

    // Another IP is not affected.
    requestOtp('9876543214', '198.51.100.7')->assertCreated();
});

it('does not send an SMS when a request is refused', function () {
    requestOtp()->assertCreated();
    requestOtp()->assertStatus(429);
    expect(sms()->sent)->toHaveCount(1);
});
