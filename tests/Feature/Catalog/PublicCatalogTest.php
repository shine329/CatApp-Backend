<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\FormSchemaStatus;
use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Catalog\Models\ServiceCategory;

beforeEach(function () {
    catalogSeed();
});

it('lists active event categories in sort order with recommended services and questions', function () {
    $res = $this->getJson('/api/v1/public/catalog/event-categories')->assertOk();
    $data = $res->json('data');

    expect(array_column($data, 'id'))->toBe([
        'wedding', 'engagement', 'reception', 'birthday', 'anniversary', 'housewarming', 'baby_shower',
        'corporate', 'conference', 'private_party', 'family_gathering', 'cultural', 'other',
    ]);

    $wedding = $data[0];
    expect($wedding)->toMatchArray([
        'id' => 'wedding',
        'name' => 'Wedding',
        'iconKey' => 'wedding',
        'recommendedServiceIds' => ['catering', 'photography', 'videography', 'decoration', 'venue', 'makeup'],
        'sortOrder' => 1,
        'active' => true,
        'isCustom' => false,
    ])
        ->and($wedding['coverImageUrl'])->toStartWith('https://images.unsplash.com/')
        ->and($wedding['questions']['id'])->toBe('event_wedding')
        ->and($wedding['questions']['version'])->toBe(1)
        ->and(array_column($wedding['questions']['fields'], 'id'))->toBe(['tradition', 'functions'])
        ->and($wedding['questions']['fields'][0])->not->toHaveKey('active')
        ->and($data[1]['questions'])->toBeNull()
        ->and($data[12]['isCustom'])->toBeTrue();
});

it('hides inactive event categories and inactive recommended services', function () {
    EventCategory::query()->whereKey('engagement')->update(['active' => false]);
    ServiceCategory::query()->whereKey('videography')->update(['active' => false]);

    $data = $this->getJson('/api/v1/public/catalog/event-categories')->assertOk()->json('data');

    expect(array_column($data, 'id'))->not->toContain('engagement')
        ->and($data[0]['recommendedServiceIds'])->toBe(['catering', 'photography', 'decoration', 'venue', 'makeup']);

    $services = $this->getJson('/api/v1/public/catalog/service-categories')->assertOk()->json('data');
    expect(array_column($services, 'id'))->not->toContain('videography');
    $catering = collect($services)->firstWhere('id', 'catering');
    expect($catering['eventCategoryIds'])->not->toContain('engagement');
});

it('lists active service categories with their form key and event types', function () {
    $data = $this->getJson('/api/v1/public/catalog/service-categories')->assertOk()->json('data');

    expect($data)->toHaveCount(16)
        ->and($data[0])->toMatchArray([
            'id' => 'catering',
            'name' => 'Catering',
            'iconKey' => 'catering',
            'formSchemaId' => 'catering',
            'parentId' => null,
            'sortOrder' => 1,
            'active' => true,
        ])
        ->and($data[0]['eventCategoryIds'])->toContain('wedding', 'birthday', 'other');
});

it('returns the latest published version of each form, without inactive fields or drafts', function () {
    // catering: v1 published (seed) → v2 published with an inactive field, v1 archived; v3 draft.
    FormSchema::query()->where('schema_key', 'catering')->update(['status' => 'archived']);
    catalogForm('catering', 2, FormSchemaStatus::Published, [
        catalogField('guests', 'number', ['required' => true]),
        catalogField('secret', 'text', ['active' => false]),
    ], 'Catering v2');
    catalogForm('catering', 3, FormSchemaStatus::Draft, [catalogField('draftOnly')]);
    // a key with only a draft is not listed
    catalogForm('brand_new', 1, FormSchemaStatus::Draft, [catalogField('x')]);

    $data = $this->getJson('/api/v1/public/catalog/form-schemas')->assertOk()->json('data');
    $byId = collect($data)->keyBy('id');

    expect($byId)->toHaveKey('catering')
        ->and($byId)->not->toHaveKey('brand_new')
        ->and($byId['catering']['version'])->toBe(2)
        ->and($byId['catering']['title'])->toBe('Catering v2')
        ->and(array_column($byId['catering']['fields'], 'id'))->toBe(['guests'])
        ->and($byId['catering'])->not->toHaveKey('status')
        ->and($byId)->toHaveKey('event_wedding');
});

it('sends cache headers and answers 304 to a matching If-None-Match', function () {
    $res = $this->get('/api/v1/public/catalog/service-categories')->assertOk();
    $etag = $res->headers->get('ETag');

    expect($etag)->toMatch('/^"[0-9a-f]{64}"$/')
        ->and($res->headers->get('Cache-Control'))->toContain('public')
        ->and($res->headers->get('Cache-Control'))->toContain('max-age=300');

    $this->get('/api/v1/public/catalog/service-categories', ['If-None-Match' => $etag])
        ->assertStatus(304)
        ->assertHeader('ETag', $etag);

    $this->get('/api/v1/public/catalog/service-categories', ['If-None-Match' => 'W/'.$etag.', "other"'])->assertStatus(304);
    $this->get('/api/v1/public/catalog/service-categories', ['If-None-Match' => '"stale"'])->assertOk();
});

it('changes the ETag after a catalogue write', function () {
    $before = $this->get('/api/v1/public/catalog/event-categories')->headers->get('ETag');

    $this->actingAs(catalogAdmin(), 'staff')
        ->putJson('/api/v1/admin/catalog/event-categories/birthday', ['name' => 'Birthday party'])
        ->assertOk();
    forgetGuards();

    $res = $this->get('/api/v1/public/catalog/event-categories', ['If-None-Match' => $before])->assertOk();
    expect($res->headers->get('ETag'))->not->toBe($before)
        ->and(collect($res->json('data'))->firstWhere('id', 'birthday')['name'])->toBe('Birthday party');
});

it('needs no sign-in', function () {
    $this->getJson('/api/v1/public/catalog/form-schemas')->assertOk();
});
