<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Sms\SmsGateway;
use App\Modules\Identity\Support\Totp;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\FakeSmsGateway;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function (): void {
        $this->seed(RolesSeeder::class);
        $this->app->instance(SmsGateway::class, new FakeSmsGateway);
    })
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit');

// ------------------------------------------------------------------ helpers

function sms(): FakeSmsGateway
{
    /** @var FakeSmsGateway $fake */
    $fake = app(SmsGateway::class);

    return $fake;
}

/** @param list<string> $roles */
function staffUser(array $roles = ['super_admin'], UserStatus $status = UserStatus::Active): User
{
    return User::factory()->status($status)->withRoles($roles)->create();
}

function partnerUser(UserStatus $status = UserStatus::Active): User
{
    return User::factory()->partner()->status($status)->withRoles(['service_partner'])->create();
}

/** A staff user who has already enrolled TOTP. Returns [user, secret]. */
function enrolledStaff(array $roles = ['super_admin']): array
{
    $totp = new Totp;
    $secret = $totp->newSecret();
    $user = staffUser($roles);
    $user->forceFill(['mfa_secret' => $secret, 'mfa_confirmed_at' => Carbon::now()])->save();

    return [$user, $secret];
}

/** Forget resolved guards so the next request authenticates from scratch. */
function forgetGuards(): void
{
    app('auth')->forgetGuards();
}

/**
 * Runs the full phone-OTP flow and returns the verify response data.
 *
 * @return array{token: string, expiresAt: string, customer: array<string, mixed>, isNewCustomer: bool}
 */
function customerSignIn(string $phone = '9876543210', array $device = ['installationId' => 'install-abc-123', 'platform' => 'android']): array
{
    $challenge = test()->postJson('/api/v1/public/auth/otp', ['countryCode' => '+91', 'phone' => $phone])
        ->assertCreated()
        ->json('data');

    $data = test()->postJson('/api/v1/public/auth/otp/verify', [
        'challengeId' => $challenge['challengeId'],
        'code' => sms()->lastCode(),
        ...$device,
    ])->assertOk()->json('data');

    forgetGuards();

    return $data;
}

// Module test helpers: each module may add tests/Support/<Module>Helpers.php
// (plain functions), so parallel work never edits this file.
foreach (glob(__DIR__.'/Support/*Helpers.php') ?: [] as $helpers) {
    require_once $helpers;
}
