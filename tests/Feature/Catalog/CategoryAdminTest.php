<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Domain\FormSchemaStatus;
use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Catalog\Models\ServiceCategory;

beforeEach(function () {
    catalogSeed();
});

// ------------------------------------------------------------------ event categories

it('lists every event category to any staff user, inactive ones included', function () {
    EventCategory::query()->whereKey('other')->update(['active' => false]);

    $data = $this->actingAs(catalogStaff(), 'staff')
        ->getJson('/api/v1/admin/catalog/event-categories')
        ->assertOk()
        ->json('data');

    expect($data)->toHaveCount(13)
        ->and(collect($data)->firstWhere('id', 'other')['active'])->toBeFalse()
        ->and($data[0])->toHaveKeys(['id', 'name', 'description', 'coverImageUrl', 'iconKey', 'recommendedServiceIds', 'sortOrder', 'active', 'isCustom', 'questionsSchemaKey', 'version'])
        ->and($data[0]['questionsSchemaKey'])->toBe('event_wedding');
});

it('creates an event category with an id derived from the name', function () {
    $res = $this->actingAs(catalogAdmin(), 'staff')
        ->postJson('/api/v1/admin/catalog/event-categories', [
            'name' => '  Pool Party! 2026 ',
            'description' => 'Splash',
            'coverImageUrl' => 'https://cdn.example.com/pool.jpg',
            'iconKey' => 'party',
            'recommendedServiceIds' => ['catering', 'dj_music', 'catering'],
            'sortOrder' => 20,
            'active' => true,
        ])
        ->assertCreated();

    $res->assertJsonPath('data.id', 'pool_party_2026')
        ->assertJsonPath('data.name', 'Pool Party! 2026')
        ->assertJsonPath('data.recommendedServiceIds', ['catering', 'dj_music'])
        ->assertJsonPath('data.isCustom', false)
        ->assertJsonPath('data.version', 1);

    $row = EventCategory::query()->findOrFail('pool_party_2026');
    expect(json_decode((string) $row->getRawOriginal('name'), true))->toBe(['en' => 'Pool Party! 2026']);

    $log = AuditLog::query()->where('action', 'catalog.event_category_created')->firstOrFail();
    expect($log->entity_label)->toBe('Pool Party! 2026')
        ->and($log->after['recommendedServiceIds'])->toBe(['catering', 'dj_music']);
});

it('refuses an id that is already in use with 409', function () {
    $this->actingAs(catalogAdmin(), 'staff')
        ->postJson('/api/v1/admin/catalog/event-categories', ['name' => 'Wedding'])
        ->assertStatus(409)
        ->assertJsonPath('message', 'This id is already in use.');
});

it('validates event category input with the console messages', function (array $body, string $field, string $message) {
    $this->actingAs(catalogAdmin(), 'staff')
        ->postJson('/api/v1/admin/catalog/event-categories', $body)
        ->assertUnprocessable()
        ->assertJsonPath('message', $message)
        ->assertJsonPath("errors.{$field}.0", $message);
})->with([
    'blank name' => [['name' => '   '], 'name', 'Name is required.'],
    'unknown service' => [['name' => 'Gala', 'recommendedServiceIds' => ['catering', 'juggling']], 'recommendedServiceIds', 'Unknown service: juggling.'],
    'unknown questions form' => [['name' => 'Gala', 'questionsSchemaKey' => 'event_gala'], 'questionsSchemaKey', 'There is no form with this key.'],
    'bad id' => [['name' => 'Gala', 'id' => 'Gala Night'], 'id', 'Use lower-case letters, numbers and _ for the id (at most 64).'],
    'http image' => [['name' => 'Gala', 'coverImageUrl' => 'http://insecure.example.com/x.jpg'], 'coverImageUrl', 'Use an https:// image address or an uploaded image.'],
]);

it('updates an event category, keeping fields the console does not send', function () {
    $res = $this->actingAs(catalogAdmin(), 'staff')
        ->putJson('/api/v1/admin/catalog/event-categories/wedding', [
            'id' => 'wedding',
            'name' => 'Wedding',
            'description' => 'All the functions.',
            'coverImageUrl' => 'https://cdn.example.com/w.jpg',
            'iconKey' => 'wedding',
            'recommendedServiceIds' => ['venue', 'catering'],
            'sortOrder' => 1,
            'active' => true,
        ], ['If-Unmodified-Since-Version' => '1'])
        ->assertOk();

    $res->assertJsonPath('data.recommendedServiceIds', ['venue', 'catering'])
        ->assertJsonPath('data.questionsSchemaKey', 'event_wedding')
        ->assertJsonPath('data.isCustom', false)
        ->assertJsonPath('data.version', 2);

    $log = AuditLog::query()->where('action', 'catalog.event_category_updated')->firstOrFail();
    expect($log->before['description'])->toBe('Ceremonies, rituals and the celebrations around them.')
        ->and($log->after['description'])->toBe('All the functions.');
});

it('bumps the version when only the recommended services change', function () {
    $this->actingAs(catalogAdmin(), 'staff')
        ->putJson('/api/v1/admin/catalog/event-categories/other', [
            'name' => 'Other or custom event',
            'description' => 'Something else? Describe it and we will help.',
            'recommendedServiceIds' => ['catering'],
        ])
        ->assertOk()
        ->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.isCustom', true);
});

it('can clear the questions form and set isCustom explicitly', function () {
    $this->actingAs(catalogAdmin(), 'staff')
        ->putJson('/api/v1/admin/catalog/event-categories/wedding', ['name' => 'Wedding', 'questionsSchemaKey' => null, 'isCustom' => true])
        ->assertOk()
        ->assertJsonPath('data.questionsSchemaKey', null)
        ->assertJsonPath('data.isCustom', true);
});

it('returns 409 with the current version when the version header is stale', function () {
    $this->actingAs(catalogAdmin(), 'staff')
        ->putJson('/api/v1/admin/catalog/event-categories/wedding', ['name' => 'Wedding'], ['If-Unmodified-Since-Version' => '7'])
        ->assertStatus(409)
        ->assertJsonPath('currentVersion', 1);
});

it('returns 404 when updating an unknown event category', function () {
    $this->actingAs(catalogAdmin(), 'staff')
        ->putJson('/api/v1/admin/catalog/event-categories/zumba', ['name' => 'Zumba'])
        ->assertNotFound();
});

it('lets content managers edit event categories but not service categories', function () {
    $user = catalogStaff(['content.manage']);

    $this->actingAs($user, 'staff')
        ->postJson('/api/v1/admin/catalog/event-categories', ['name' => 'Naming ceremony'])
        ->assertCreated()
        ->assertJsonPath('data.id', 'naming_ceremony');

    $this->actingAs($user, 'staff')
        ->postJson('/api/v1/admin/catalog/service-categories', ['name' => 'Fireworks'])
        ->assertForbidden()
        ->assertJsonPath('message', 'You do not have permission to do this.');
});

it('refuses catalogue writes without permission and catalogue access to partner users', function () {
    $this->actingAs(catalogStaff(), 'staff')
        ->postJson('/api/v1/admin/catalog/event-categories', ['name' => 'Gala'])
        ->assertForbidden();
    forgetGuards();

    $this->actingAs(partnerUser()->refresh(), 'partner')
        ->getJson('/api/v1/admin/catalog/event-categories')
        ->assertUnauthorized();
    forgetGuards();

    $this->getJson('/api/v1/admin/catalog/event-categories')->assertUnauthorized();
});

// ------------------------------------------------------------------ service categories

it('lists every service category to any staff user', function () {
    $data = $this->actingAs(catalogStaff(), 'staff')
        ->getJson('/api/v1/admin/catalog/service-categories')
        ->assertOk()
        ->json('data');

    expect($data)->toHaveCount(16)
        ->and($data[0])->toHaveKeys(['id', 'name', 'description', 'iconKey', 'imageUrl', 'parentId', 'formSchemaId', 'eventCategoryIds', 'sortOrder', 'active', 'version']);
});

it('creates a service category and an empty draft form for its new key', function () {
    $this->actingAs(catalogAdmin(), 'staff')
        ->postJson('/api/v1/admin/catalog/service-categories', [
            'name' => 'Fireworks',
            'description' => 'Licensed pyrotechnics.',
            'parentId' => 'entertainment',
            'eventCategoryIds' => ['wedding', 'cultural'],
            'sortOrder' => 30,
        ])
        ->assertCreated()
        ->assertJsonPath('data.id', 'fireworks')
        ->assertJsonPath('data.formSchemaId', 'fireworks')
        ->assertJsonPath('data.parentId', 'entertainment')
        ->assertJsonPath('data.eventCategoryIds', ['wedding', 'cultural'])
        ->assertJsonPath('data.iconKey', 'service');

    $form = FormSchema::query()->where('schema_key', 'fireworks')->sole();
    expect($form->status)->toBe(FormSchemaStatus::Draft)
        ->and($form->version)->toBe(1)
        ->and($form->title)->toBe('Fireworks')
        ->and($form->fields)->toBe([]);

    expect(AuditLog::query()->where('action', 'catalog.service_category_created')->exists())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'catalog.form_draft_created')->where('entity_label', 'fireworks v1')->exists())->toBeTrue();

    // Not public until a version is published.
    $keys = array_column($this->getJson('/api/v1/public/catalog/form-schemas')->json('data'), 'id');
    expect($keys)->not->toContain('fireworks');
});

it('does not add a draft when the form key already has versions', function () {
    $this->actingAs(catalogAdmin(), 'staff')
        ->postJson('/api/v1/admin/catalog/service-categories', ['name' => 'Outdoor catering', 'formSchemaId' => 'catering'])
        ->assertCreated()
        ->assertJsonPath('data.formSchemaId', 'catering');

    expect(FormSchema::query()->where('schema_key', 'catering')->count())->toBe(1);
});

it('validates service category input', function (array $body, string $field, string $message) {
    $this->actingAs(catalogAdmin(), 'staff')
        ->postJson('/api/v1/admin/catalog/service-categories', $body)
        ->assertUnprocessable()
        ->assertJsonPath("errors.{$field}.0", $message);
})->with([
    'blank name' => [['name' => ''], 'name', 'Name is required.'],
    'unknown parent' => [['name' => 'Fireworks', 'parentId' => 'nope'], 'parentId', 'Choose an existing parent service.'],
    'own parent' => [['name' => 'Fireworks', 'parentId' => 'fireworks'], 'parentId', 'A service cannot be its own parent.'],
    'unknown event type' => [['name' => 'Fireworks', 'eventCategoryIds' => ['wedding', 'moon_landing']], 'eventCategoryIds', 'Unknown event type: moon_landing.'],
    'bad form key' => [['name' => 'Fireworks', 'formSchemaId' => 'Fire Works'], 'formSchemaId', 'Use lower-case letters, numbers and _ for the form key (at most 64).'],
]);

it('refuses a parent that would create a loop', function () {
    $admin = catalogAdmin();
    $this->actingAs($admin, 'staff')
        ->putJson('/api/v1/admin/catalog/service-categories/videography', ['name' => 'Videography', 'parentId' => 'photography'])
        ->assertOk();

    $this->actingAs($admin, 'staff')
        ->putJson('/api/v1/admin/catalog/service-categories/photography', ['name' => 'Photography', 'parentId' => 'videography'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.parentId.0', 'This parent would put the service inside itself.');
});

it('updates a service category with an optional version check', function () {
    $admin = catalogAdmin();
    $this->actingAs($admin, 'staff')
        ->putJson('/api/v1/admin/catalog/service-categories/catering', [
            'name' => 'Catering',
            'description' => 'Food.',
            'imageUrl' => 'https://cdn.example.com/food.jpg',
            'eventCategoryIds' => ['wedding'],
            'active' => false,
        ], ['If-Unmodified-Since-Version' => '1'])
        ->assertOk()
        ->assertJsonPath('data.description', 'Food.')
        ->assertJsonPath('data.eventCategoryIds', ['wedding'])
        ->assertJsonPath('data.active', false)
        ->assertJsonPath('data.version', 2);

    $this->actingAs($admin, 'staff')
        ->putJson('/api/v1/admin/catalog/service-categories/catering', ['name' => 'Catering'], ['If-Unmodified-Since-Version' => '1'])
        ->assertStatus(409);

    $this->actingAs($admin, 'staff')
        ->putJson('/api/v1/admin/catalog/service-categories/catering', ['name' => 'Catering'], ['If-Unmodified-Since-Version' => 'two'])
        ->assertStatus(400);

    expect(ServiceCategory::query()->findOrFail('catering')->active)->toBeFalse()
        ->and(AuditLog::query()->where('action', 'catalog.service_category_updated')->count())->toBe(1);
});

it('replays a retried create with the same Idempotency-Key', function () {
    $admin = catalogAdmin();
    $send = fn () => $this->actingAs($admin, 'staff')
        ->postJson('/api/v1/admin/catalog/event-categories', ['name' => 'Gala dinner'], ['Idempotency-Key' => 'gala-dinner-0001']);

    $first = $send()->assertCreated();
    $second = $send()->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    expect($second->json())->toBe($first->json())
        ->and(AuditLog::query()->where('action', 'catalog.event_category_created')->count())->toBe(1);
});
