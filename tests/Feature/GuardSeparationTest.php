<?php

declare(strict_types=1);

use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\PersonalAccessToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('s3_private');
});

it('refuses a customer token on staff, partner and console routes', function (string $method, string $uri) {
    $session = customerSignIn();

    $this->withToken($session['token'])->json($method, $uri)->assertUnauthorized();
})->with([
    'admin permissions' => ['GET', '/api/v1/admin/permissions'],
    'admin roles' => ['GET', '/api/v1/admin/roles'],
    'admin uploads' => ['POST', '/api/v1/admin/uploads'],
    'partner uploads' => ['POST', '/api/v1/partner/uploads'],
    'console me' => ['GET', '/api/v1/auth/me'],
]);

it('refuses a staff session on customer and partner routes', function () {
    $staff = staffUser();
    $this->actingAs($staff, 'staff');

    $this->getJson('/api/v1/admin/permissions')->assertOk();
    $this->postJson('/api/v1/app/devices', ['fcmToken' => 'x', 'platform' => 'android'])->assertUnauthorized();
    $this->postJson('/api/v1/partner/uploads')->assertUnauthorized();
});

it('refuses a partner session on customer and staff routes', function () {
    $partner = partnerUser();
    $this->actingAs($partner, 'partner');

    $this->postJson('/api/v1/partner/uploads', [
        'file' => UploadedFile::fake()->image('portfolio.jpg'),
        'purpose' => 'partner_portfolio',
    ])->assertCreated();
    $this->getJson('/api/v1/admin/permissions')->assertUnauthorized();
    $this->postJson('/api/v1/app/devices', ['fcmToken' => 'x', 'platform' => 'android'])->assertUnauthorized();
});

it('keeps a real staff sign-in off the partner guard', function () {
    $partner = partnerUser();
    $this->postJson('/api/v1/auth/login', ['email' => $partner->email, 'password' => 'correct-horse-battery'])->assertOk();

    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.workspaces', ['partner']);
    $this->getJson('/api/v1/admin/permissions')->assertUnauthorized();
});

it('refuses a staff user on the partner workspace even when put on the partner guard', function () {
    $staff = staffUser();
    $this->actingAs($staff, 'partner');

    $this->postJson('/api/v1/partner/uploads')->assertForbidden();
});

it('checks permissions on staff routes (any-of)', function () {
    $this->actingAs(staffUser(['customer_care']), 'staff')->getJson('/api/v1/admin/users')->assertForbidden();
    forgetGuards();
    $this->actingAs(staffUser(['super_admin']), 'staff')->getJson('/api/v1/admin/users')->assertOk();
});

it('grants extra permissions on top of roles', function () {
    $user = staffUser(['customer_care']);
    $user->syncExtraPermissions(['users.manage']);

    $this->actingAs($user, 'staff')->getJson('/api/v1/admin/users')->assertOk();
});

it('refuses a token whose device was revoked', function () {
    $session = customerSignIn();
    $token = PersonalAccessToken::findToken($session['token']);
    Device::query()->whereKey($token->device_id)->update(['revoked_at' => now()]);

    $this->withToken($session['token'])->postJson('/api/v1/app/devices', ['fcmToken' => 'x', 'platform' => 'android'])->assertUnauthorized();
});

it('refuses a token issued to a non-customer model', function () {
    $staff = staffUser();
    // Even if a token row existed for a users row, the customer guard must not accept it.
    $plain = 'catapp_'.str_repeat('a', 40);
    DB::table('personal_access_tokens')->insert([
        'tokenable_type' => 'user',
        'tokenable_id' => $staff->id,
        'name' => 'forged',
        'token' => hash('sha256', str_repeat('a', 40)),
        'abilities' => '["*"]',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $id = DB::table('personal_access_tokens')->value('id');

    $this->withToken($id.'|'.$plain)->postJson('/api/v1/app/devices', ['fcmToken' => 'x', 'platform' => 'android'])->assertUnauthorized();
});

it('returns 401 JSON, never a redirect, for anonymous requests', function () {
    $this->get('/api/v1/admin/permissions')->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
    $this->get('/api/v1/app/files/abc')->assertUnauthorized();
});

it('lets any staff user read roles', function () {
    $this->actingAs(staffUser(['customer_care']), 'staff')->getJson('/api/v1/admin/roles')->assertOk()->assertJsonCount(6, 'data');
});
