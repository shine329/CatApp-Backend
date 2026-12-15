<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Domain\FormSchemaStatus;
use App\Modules\Catalog\Models\FormSchema;

beforeEach(function () {
    catalogSeed();
});

function formDraftBody(array $fields, ?string $title = 'Catering'): array
{
    return ['id' => 'catering', 'title' => $title, 'version' => 99, 'status' => 'published', 'fields' => $fields];
}

it('creates a draft as the next version, then replaces it on the next save', function () {
    $admin = catalogAdmin();

    $this->actingAs($admin, 'staff')
        ->putJson('/api/v1/admin/catalog/forms/catering/draft', formDraftBody([
            catalogField('guests', 'number', ['required' => true, 'min' => 1, 'max' => 5000, 'allowUndecided' => true]),
            catalogField('style', 'singleSelect', ['options' => ['Buffet', '', 'Plated']]),
        ]))
        ->assertOk()
        ->assertJsonPath('data.id', 'catering')
        ->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.publishedAt', null)
        ->assertJsonPath('data.fields.1.options', ['Buffet', 'Plated'])
        ->assertJsonPath('data.fields.0.allowUndecided', true);

    $this->actingAs($admin, 'staff')
        ->putJson('/api/v1/admin/catalog/forms/catering/draft', formDraftBody([catalogField('guests', 'number')], 'Catering 2'), ['If-Unmodified-Since-Version' => '2'])
        ->assertOk()
        ->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.title', 'Catering 2');

    expect(FormSchema::query()->where('schema_key', 'catering')->count())->toBe(2)
        ->and(FormSchema::latestPublished('catering')?->version)->toBe(1);

    $created = AuditLog::query()->where('action', 'catalog.form_draft_created')->firstOrFail();
    $saved = AuditLog::query()->where('action', 'catalog.form_draft_saved')->firstOrFail();
    expect($created->entity_label)->toBe('catering v2')
        ->and($created->after)->toBe(['title' => 'Catering', 'fields' => ['guests', 'style']])
        ->and($saved->before)->toBe(['title' => 'Catering', 'fields' => ['guests', 'style']])
        ->and($saved->after)->toBe(['title' => 'Catering 2', 'fields' => ['guests']]);
});

it('checks the draft version when the header is sent', function () {
    $admin = catalogAdmin();
    $this->actingAs($admin, 'staff')->putJson('/api/v1/admin/catalog/forms/catering/draft', formDraftBody([catalogField('a')]))->assertOk();

    $this->actingAs($admin, 'staff')
        ->putJson('/api/v1/admin/catalog/forms/catering/draft', formDraftBody([catalogField('b')]), ['If-Unmodified-Since-Version' => '1'])
        ->assertStatus(409)
        ->assertJsonPath('currentVersion', 2);
});

it('starts a brand-new key at version 1', function () {
    $this->actingAs(catalogAdmin(), 'staff')
        ->putJson('/api/v1/admin/catalog/forms/event_gala/draft', ['id' => 'event_gala', 'title' => null, 'fields' => [catalogField('dressCode')]])
        ->assertOk()
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.status', 'draft');
});

it('validates draft fields with the console messages', function (array $fields, string $key, string $message) {
    $errors = $this->actingAs(catalogAdmin(), 'staff')
        ->putJson('/api/v1/admin/catalog/forms/catering/draft', formDraftBody($fields))
        ->assertUnprocessable()
        ->assertJsonPath('message', $message)
        ->json('errors');

    // Keys hold dots (fields.0.id), so read them directly rather than by path.
    expect($errors)->toBe([$key => [$message]]);
})->with([
    'bad key' => [[catalogField('1st')], 'fields.0.id', 'Field keys must start with a letter and use letters, numbers or _.'],
    'key with dash' => [[catalogField('a-b')], 'fields.0.id', 'Field keys must start with a letter and use letters, numbers or _.'],
    'duplicate key' => [[catalogField('a'), catalogField('a')], 'fields.1.id', 'Field keys must be unique.'],
    'blank label' => [[catalogField('a', 'text', ['label' => '  '])], 'fields.0.label', 'Every field needs a label.'],
    'select options' => [[catalogField('a', 'multiSelect', ['label' => 'Meals', 'options' => ['Lunch', ' ']])], 'fields.0.options', '“Meals” needs at least two options.'],
    'missing dependency' => [[catalogField('a', 'text', ['label' => 'Which?', 'visibleWhen' => ['fieldId' => 'b', 'equals' => true]])], 'fields.0.visibleWhen', '“Which?” depends on a field that does not exist.'],
    'self dependency' => [[catalogField('a', 'text', ['label' => 'Which?', 'visibleWhen' => ['fieldId' => 'a', 'equals' => true]])], 'fields.0.visibleWhen', '“Which?” cannot depend on itself.'],
    'unknown type' => [[catalogField('a', 'colour')], 'fields.0.type', 'Choose one of the field types: text, longText, number, singleSelect, multiSelect, boolean, date, time, file, image.'],
    'min above max' => [[catalogField('a', 'number', ['label' => 'Guests', 'min' => 10, 'max' => 5])], 'fields.0.min', '“Guests”: the minimum is above the maximum.'],
    'circular' => [[
        catalogField('a', 'boolean', ['label' => 'A', 'visibleWhen' => ['fieldId' => 'b', 'equals' => true]]),
        catalogField('b', 'boolean', ['label' => 'B', 'visibleWhen' => ['fieldId' => 'a', 'equals' => true]]),
    ], 'fields.0.visibleWhen', '“A” is part of a circular condition.'],
    'not a list' => [['a' => catalogField('a')], 'fields', 'Send the fields as a list.'],
]);

it('refuses a draft whose id does not match the address', function () {
    $this->actingAs(catalogAdmin(), 'staff')
        ->putJson('/api/v1/admin/catalog/forms/catering/draft', ['id' => 'photography', 'fields' => []])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['id']);
});

it('publishes the draft and archives the previous published version', function () {
    $admin = catalogAdmin();
    $this->actingAs($admin, 'staff')->putJson('/api/v1/admin/catalog/forms/catering/draft', formDraftBody([
        catalogField('guests', 'number'),
        catalogField('old', 'text', ['active' => false]),
    ]))->assertOk();

    $this->actingAs($admin, 'staff')
        ->postJson('/api/v1/admin/catalog/forms/catering/publish')
        ->assertOk()
        ->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.status', 'published')
        ->assertJsonPath('data.publishedBy', $admin->name);

    $versions = $this->actingAs($admin, 'staff')->getJson('/api/v1/admin/catalog/forms/catering/versions')->assertOk()->json('data');
    expect(array_column($versions, 'version'))->toBe([2, 1])
        ->and(array_column($versions, 'status'))->toBe(['published', 'archived'])
        ->and($versions[0]['publishedAt'])->not->toBeNull();

    $log = AuditLog::query()->where('action', 'catalog.form_published')->firstOrFail();
    expect($log->after)->toEqual(['version' => 2, 'fields' => 2])
        ->and($log->entity_label)->toBe('catering v2');

    // Public: v2 with the inactive field removed.
    $public = collect($this->getJson('/api/v1/public/catalog/form-schemas')->json('data'))->firstWhere('id', 'catering');
    expect($public['version'])->toBe(2)
        ->and(array_column($public['fields'], 'id'))->toBe(['guests']);
});

it('refuses to publish without a draft or without an active field', function () {
    $admin = catalogAdmin();
    $this->actingAs($admin, 'staff')
        ->postJson('/api/v1/admin/catalog/forms/catering/publish')
        ->assertStatus(409)
        ->assertJsonPath('message', 'There is no draft to publish.');

    $this->actingAs($admin, 'staff')->putJson('/api/v1/admin/catalog/forms/catering/draft', formDraftBody([catalogField('a', 'text', ['active' => false])]))->assertOk();
    $this->actingAs($admin, 'staff')
        ->postJson('/api/v1/admin/catalog/forms/catering/publish')
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Add at least one active field.');

    expect(FormSchema::latestPublished('catering')?->version)->toBe(1);
});

it('reads the latest published version, a given version, or null', function () {
    catalogForm('catering', 2, FormSchemaStatus::Draft, [catalogField('draftField')]);
    $staff = catalogStaff();

    $this->actingAs($staff, 'staff')->getJson('/api/v1/admin/catalog/forms/catering')
        ->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.status', 'published');
    $this->actingAs($staff, 'staff')->getJson('/api/v1/admin/catalog/forms/catering?version=2')
        ->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.fields.0.id', 'draftField');
    $this->actingAs($staff, 'staff')->getJson('/api/v1/admin/catalog/forms/catering?version=9')
        ->assertOk()->assertExactJson(['data' => null]);
    $this->actingAs($staff, 'staff')->getJson('/api/v1/admin/catalog/forms/unknown_key')
        ->assertOk()->assertExactJson(['data' => null]);
    $this->actingAs($staff, 'staff')->getJson('/api/v1/admin/catalog/forms/unknown_key/versions')
        ->assertOk()->assertExactJson(['data' => []]);
});

it('needs catalog.manage to save or publish forms', function () {
    $user = catalogStaff(['content.manage']);

    $this->actingAs($user, 'staff')->putJson('/api/v1/admin/catalog/forms/catering/draft', formDraftBody([catalogField('a')]))->assertForbidden();
    $this->actingAs($user, 'staff')->postJson('/api/v1/admin/catalog/forms/catering/publish')->assertForbidden();
});

it('edits event question forms by key (decision 5)', function () {
    $admin = catalogAdmin();
    $this->actingAs($admin, 'staff')->putJson('/api/v1/admin/catalog/forms/event_wedding/draft', [
        'id' => 'event_wedding',
        'fields' => [catalogField('tradition', 'singleSelect', ['options' => ['Hindu', 'Christian']]), catalogField('mehendi', 'boolean')],
    ])->assertOk();
    $this->actingAs($admin, 'staff')->postJson('/api/v1/admin/catalog/forms/event_wedding/publish')->assertOk();
    forgetGuards();

    $wedding = collect($this->getJson('/api/v1/public/catalog/event-categories')->json('data'))->firstWhere('id', 'wedding');
    expect($wedding['questions']['version'])->toBe(2)
        ->and(array_column($wedding['questions']['fields'], 'id'))->toBe(['tradition', 'mehendi']);
});
