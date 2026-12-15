<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;

it('updates the own profile when If-Unmodified-Since-Version matches and bumps the version', function () {
    $user = staffUser();
    expect($user->version)->toBe(1);

    $this->actingAs($user, 'staff')
        ->patchJson('/api/v1/auth/me', ['name' => 'Asha Menon', 'title' => 'Lead'], ['If-Unmodified-Since-Version' => '1'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Asha Menon')
        ->assertJsonPath('data.version', 2);

    $log = AuditLog::query()->where('action', 'user.profile_updated')->firstOrFail();
    expect($log->before)->toMatchArray(['title' => null])
        ->and($log->after)->toMatchArray(['name' => 'Asha Menon', 'title' => 'Lead']);
});

it('returns 409 with the current version when the version is stale', function () {
    $user = staffUser();
    $user->forceFill(['title' => 'Changed elsewhere'])->save(); // version 2

    $this->actingAs($user, 'staff')
        ->patchJson('/api/v1/auth/me', ['name' => 'Late edit'], ['If-Unmodified-Since-Version' => '1'])
        ->assertConflict()
        ->assertExactJson([
            'message' => 'This record was changed by someone else. Reload it and try again.',
            'currentVersion' => 2,
        ]);

    expect($user->refresh()->name)->not->toBe('Late edit');
});

it('rejects a malformed version header with 400', function () {
    $this->actingAs(staffUser(), 'staff')
        ->patchJson('/api/v1/auth/me', ['name' => 'X'], ['If-Unmodified-Since-Version' => '2026-12-14T10:00:00Z'])
        ->assertStatus(400);
});

it('allows the update without the header on this endpoint', function () {
    $this->actingAs(staffUser(), 'staff')
        ->patchJson('/api/v1/auth/me', ['title' => 'Ops'])
        ->assertOk()
        ->assertJsonPath('data.version', 2);
});
