<?php

declare(strict_types=1);

use App\Modules\Audit\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;

it('echoes a well-formed X-Request-Id and generates one otherwise', function () {
    $this->getJson('/api/v1/admin/permissions', ['X-Request-Id' => 'client-req-12345'])
        ->assertHeader('X-Request-Id', 'client-req-12345');

    $generated = $this->getJson('/api/v1/admin/permissions', ['X-Request-Id' => 'bad id with spaces'])
        ->headers->get('X-Request-Id');
    expect($generated)->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/');
});

it('stores the request id on audit entries', function () {
    $user = staffUser();
    $this->actingAs($user, 'staff')
        ->patchJson('/api/v1/auth/me', ['title' => 'Ops'], ['X-Request-Id' => 'trace-abcdef-01'])
        ->assertOk();

    expect(AuditLog::query()->where('action', 'user.profile_updated')->value('request_id'))->toBe('trace-abcdef-01');
});

it('keeps the audit log append-only', function () {
    $log = Audit::record('test.event');

    expect(fn () => $log->update(['action' => 'tampered']))->toThrow(LogicException::class)
        ->and(fn () => $log->delete())->toThrow(LogicException::class);
    expect(AuditLog::query()->value('action'))->toBe('test.event');
});

it('wraps single resources in data', function () {
    $this->actingAs(staffUser(), 'staff')->getJson('/api/v1/admin/permissions')
        ->assertOk()
        ->assertJsonStructure(['data' => [['key', 'label']]])
        ->assertJsonCount(51, 'data');
});

it('puts camelCase pagination meta next to data', function () {
    $page = new LengthAwarePaginator([['a' => 1], ['a' => 2]], 42, 2, 3);
    $res = ApiResponse::paginated($page, fn (array $row) => ['value' => $row['a']]);

    expect($res->getData(true))->toBe([
        'data' => [['value' => 1], ['value' => 2]],
        'meta' => ['currentPage' => 3, 'perPage' => 2, 'total' => 42, 'lastPage' => 21],
    ]);
});

it('returns JSON errors for unknown API routes', function () {
    $this->get('/api/v1/nope')->assertNotFound()->assertJsonStructure(['message']);
});

it('answers the health check', function () {
    $this->get('/up')->assertOk();
});

it('blocks UPDATE and DELETE on audit_logs at the database level (PostgreSQL)', function () {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('The append-only trigger exists on PostgreSQL only.');
    }

    $log = Audit::record('test.event');

    // Each attempt runs in a savepoint, so the outer test transaction survives the error.
    expect(fn () => DB::transaction(fn () => DB::table('audit_logs')->where('id', $log->id)->update(['action' => 'tampered'])))
        ->toThrow(QueryException::class, 'audit_logs is append-only');
    expect(fn () => DB::transaction(fn () => DB::table('audit_logs')->where('id', $log->id)->delete()))
        ->toThrow(QueryException::class, 'audit_logs is append-only');
});
