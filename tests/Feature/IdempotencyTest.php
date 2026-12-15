<?php

declare(strict_types=1);

use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\Device;
use App\Shared\Models\IdempotencyKey;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('s3_private');
});

it('replays the stored response for a repeated key without running the action again', function () {
    $session = customerSignIn();
    $headers = ['Idempotency-Key' => 'device-key-0001'];
    $body = ['fcmToken' => 'fcm-1', 'platform' => 'android'];

    $first = $this->withToken($session['token'])->postJson('/api/v1/app/devices', $body, $headers)->assertOk();
    $first->assertHeaderMissing('Idempotent-Replayed');

    // Change the device behind the API's back: a replay must not touch it.
    Device::query()->update(['fcm_token' => 'changed-elsewhere']);

    $second = $this->withToken($session['token'])->postJson('/api/v1/app/devices', $body, $headers)->assertOk();
    $second->assertHeader('Idempotent-Replayed', 'true');

    expect($second->json())->toBe($first->json())
        ->and(Device::query()->value('fcm_token'))->toBe('changed-elsewhere');
});

it('creates one attachment for a retried upload', function () {
    $user = staffUser();
    $file = UploadedFile::fake()->create('quote.pdf', 20, 'application/pdf');
    file_put_contents($file->getRealPath(), "%PDF-1.4\n%âãÏÓ\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");

    $send = fn () => $this->actingAs($user, 'staff')->post('/api/v1/admin/uploads', [
        'file' => $file,
        'purpose' => 'general',
    ], ['Idempotency-Key' => 'upload-key-0001', 'Accept' => 'application/json']);

    $a = $send()->assertCreated();
    $b = $send()->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    expect($b->json('data.id'))->toBe($a->json('data.id'))
        ->and(Attachment::query()->count())->toBe(1);
});

it('returns 422 when the key is reused with a different body', function () {
    $session = customerSignIn();
    $headers = ['Idempotency-Key' => 'device-key-0002'];

    $this->withToken($session['token'])->postJson('/api/v1/app/devices', ['fcmToken' => 'a', 'platform' => 'android'], $headers)->assertOk();
    $this->withToken($session['token'])->postJson('/api/v1/app/devices', ['fcmToken' => 'b', 'platform' => 'android'], $headers)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This Idempotency-Key was already used for a different request.');
});

it('scopes keys per actor', function () {
    $one = customerSignIn('9876543210', ['installationId' => 'i-1', 'platform' => 'android']);
    $two = customerSignIn('9876543211', ['installationId' => 'i-2', 'platform' => 'android']);
    $headers = ['Idempotency-Key' => 'same-key-for-both'];

    $this->withToken($one['token'])->postJson('/api/v1/app/devices', ['fcmToken' => 'f-1', 'platform' => 'android'], $headers)->assertOk();
    forgetGuards();
    $this->withToken($two['token'])->postJson('/api/v1/app/devices', ['fcmToken' => 'f-2', 'platform' => 'android'], $headers)
        ->assertOk()
        ->assertHeaderMissing('Idempotent-Replayed');

    expect(Device::query()->whereNotNull('fcm_token')->count())->toBe(2);
});

it('returns 409 while the first request with the key is still running', function () {
    $session = customerSignIn();
    $account = CustomerAccount::query()->firstOrFail();
    IdempotencyKey::query()->create([
        'actor' => 'CustomerAccount:'.$account->id,
        'route' => 'POST api/v1/app/devices',
        'key' => 'in-flight-key-1',
        'fingerprint' => hash('sha256', json_encode(['body' => ['fcmToken' => 'a', 'platform' => 'android'], 'files' => []])),
        'expires_at' => now()->addDay(),
    ]);

    $this->withToken($session['token'])
        ->postJson('/api/v1/app/devices', ['fcmToken' => 'a', 'platform' => 'android'], ['Idempotency-Key' => 'in-flight-key-1'])
        ->assertConflict();
});

it('runs the request again once the stored key has expired (24 h)', function () {
    $session = customerSignIn();
    $headers = ['Idempotency-Key' => 'device-key-0003'];
    $body = ['fcmToken' => 'fcm-3', 'platform' => 'android'];

    $this->withToken($session['token'])->postJson('/api/v1/app/devices', $body, $headers)->assertOk();
    $this->travel(25)->hours();
    // The sliding token is still valid after 25 hours.
    $this->withToken($session['token'])->postJson('/api/v1/app/devices', $body, $headers)
        ->assertOk()
        ->assertHeaderMissing('Idempotent-Replayed');
});

it('does not store validation failures, so a corrected retry runs', function () {
    $session = customerSignIn();
    $headers = ['Idempotency-Key' => 'device-key-0004'];

    $this->withToken($session['token'])->postJson('/api/v1/app/devices', ['platform' => 'android'], $headers)->assertUnprocessable();
    expect(IdempotencyKey::query()->count())->toBe(0);
});

it('rejects a malformed key with 400', function () {
    $session = customerSignIn();
    $this->withToken($session['token'])
        ->postJson('/api/v1/app/devices', ['fcmToken' => 'a', 'platform' => 'android'], ['Idempotency-Key' => 'short'])
        ->assertStatus(400);
});

it('works normally without a key', function () {
    $session = customerSignIn();
    $this->withToken($session['token'])->postJson('/api/v1/app/devices', ['fcmToken' => 'a', 'platform' => 'android'])->assertOk();
    expect(IdempotencyKey::query()->count())->toBe(0);
});
