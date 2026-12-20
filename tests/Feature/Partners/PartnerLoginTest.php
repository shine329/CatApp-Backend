<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserInvitation;
use App\Modules\Partners\Domain\AccountStatus;
use Illuminate\Support\Facades\Mail;

// Staff set a partner's portal login (email + password) without the invitation email.

beforeEach(function () {
    Mail::fake();
    partnersSeedServices();
});

it('creates a login for a partner without one, and the partner can sign in', function () {
    $partner = partnersMake();
    $this->actingAs(partnersStaffWith(['partners.view', 'partners.manage']), 'staff');

    $this->getJson("/api/v1/admin/partners/{$partner->id}/login")->assertOk()->assertJsonPath('data', null);
    $this->putJson("/api/v1/admin/partners/{$partner->id}/login", ['email' => 'Owner@Studio.test', 'password' => 'portal-pass-123'])
        ->assertOk()->assertJsonPath('data.email', 'owner@studio.test')->assertJsonPath('data.status', 'active');

    $user = User::query()->where('partner_id', $partner->id)->sole();
    expect($user->roles()->pluck('key')->all())->toBe(['service_partner']);

    auth('staff')->logout();
    $this->postJson('/api/v1/auth/login', ['email' => 'owner@studio.test', 'password' => 'portal-pass-123'])
        ->assertOk()->assertJsonPath('data.mfaRequired', false);
});

it('activates an invited login and replaces its email and password', function () {
    $partner = partnersMake();
    $user = partnersUserFor($partner, UserStatus::Invited);
    UserInvitation::query()->create(['user_id' => $user->id, 'token_hash' => str_repeat('a', 64), 'expires_at' => now()->addDay(), 'created_at' => now()]);
    $this->actingAs(partnersStaffWith(['partners.view', 'partners.manage']), 'staff');

    $this->putJson("/api/v1/admin/partners/{$partner->id}/login", ['email' => 'new@studio.test', 'password' => 'portal-pass-123'])
        ->assertOk()->assertJsonPath('data.status', 'active');

    expect(User::query()->where('partner_id', $partner->id)->count())->toBe(1)
        ->and($user->refresh()->email)->toBe('new@studio.test')
        ->and(UserInvitation::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('keeps a suspended login suspended', function () {
    $partner = partnersMake();
    partnersUserFor($partner, UserStatus::Suspended);
    $this->actingAs(partnersStaffWith(['partners.view', 'partners.manage']), 'staff');

    $this->putJson("/api/v1/admin/partners/{$partner->id}/login", ['email' => 'x@studio.test', 'password' => 'portal-pass-123'])
        ->assertOk()->assertJsonPath('data.status', 'suspended');
});

it('still refuses sign-in while the partner account is not active', function () {
    $partner = partnersMake(['account_status' => AccountStatus::Pending]);
    $this->actingAs(partnersStaffWith(['partners.view', 'partners.manage']), 'staff');
    $this->putJson("/api/v1/admin/partners/{$partner->id}/login", ['email' => 'p@studio.test', 'password' => 'portal-pass-123'])->assertOk();

    auth('staff')->logout();
    $this->postJson('/api/v1/auth/login', ['email' => 'p@studio.test', 'password' => 'portal-pass-123'])->assertForbidden();
});

it('validates input, refuses a taken email and needs partners.manage', function () {
    $partner = partnersMake();
    $other = staffUser(['customer_care']);
    $this->actingAs(partnersStaffWith(['partners.view']), 'staff');
    $this->putJson("/api/v1/admin/partners/{$partner->id}/login", ['email' => 'a@studio.test', 'password' => 'portal-pass-123'])->assertForbidden();

    $this->actingAs(partnersStaffWith(['partners.view', 'partners.manage']), 'staff');
    $this->putJson("/api/v1/admin/partners/{$partner->id}/login", ['email' => 'nope', 'password' => 'portal-pass-123'])
        ->assertUnprocessable()->assertJsonPath('errors.email', ['Invalid']);
    $this->putJson("/api/v1/admin/partners/{$partner->id}/login", ['email' => 'a@studio.test', 'password' => 'short'])
        ->assertUnprocessable()->assertJsonPath('errors.password', ['Too short']);
    $this->putJson("/api/v1/admin/partners/{$partner->id}/login", ['email' => $other->email, 'password' => 'portal-pass-123'])->assertConflict();
});
