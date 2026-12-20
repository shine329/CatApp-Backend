<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Content\Models\Faq;
use App\Modules\Content\Models\HomeContentBlock;
use App\Modules\Content\Models\InspirationItem;

beforeEach(function () {
    catalogSeed();
    contentSeed();
});

function inspirationBody(array $o = []): array
{
    return [
        'title' => 'Marigold mandap',
        'description' => 'Bright and traditional.',
        'imageUrl' => 'https://cdn.example.com/mandap.jpg',
        'category' => 'Wedding themes',
        'tags' => ['marigold', ' gold ', 'marigold'],
        'serviceCategoryIds' => ['decoration'],
        'eventCategoryIds' => ['wedding'],
        'published' => true,
        'featured' => false,
        'sortOrder' => 40,
        'credit' => 'Own photo, licensed to CatApp',
        ...$o,
    ];
}

// ------------------------------------------------------------------ inspiration

it('lists all inspiration items to any staff user', function () {
    InspirationItem::query()->limit(1)->update(['published' => false]);

    $data = $this->actingAs(catalogStaff(), 'staff')->getJson('/api/v1/admin/content/inspiration')->assertOk()->json('data');

    expect($data)->toHaveCount(32)
        ->and($data[0])->toHaveKeys(['id', 'title', 'description', 'imageUrl', 'category', 'tags', 'serviceCategoryIds', 'eventCategoryIds', 'published', 'featured', 'sortOrder', 'credit', 'version']);
});

it('creates, updates and deletes an inspiration item', function () {
    $user = catalogStaff(['content.manage']);

    $created = $this->actingAs($user, 'staff')
        ->postJson('/api/v1/admin/content/inspiration', inspirationBody())
        ->assertCreated()
        ->assertJsonPath('data.tags', ['marigold', 'gold'])
        ->assertJsonPath('data.version', 1)
        ->json('data');

    $this->actingAs($user, 'staff')
        ->putJson("/api/v1/admin/content/inspiration/{$created['id']}", inspirationBody(['featured' => true, 'published' => false]), ['If-Unmodified-Since-Version' => '1'])
        ->assertOk()
        ->assertJsonPath('data.featured', true)
        ->assertJsonPath('data.published', false)
        ->assertJsonPath('data.version', 2);

    $saved = AuditLog::query()->where('action', 'content.inspiration_saved')->orderBy('created_at')->orderBy('id')->get(); // ULID breaks created_at ties
    expect($saved)->toHaveCount(2)
        ->and($saved[1]->after)->toEqual(['published' => false, 'featured' => true])
        ->and($saved[1]->entity_label)->toBe('Marigold mandap');

    $this->actingAs($user, 'staff')->deleteJson("/api/v1/admin/content/inspiration/{$created['id']}")->assertNoContent();
    expect(InspirationItem::query()->find($created['id']))->toBeNull()
        ->and(AuditLog::query()->where('action', 'content.inspiration_deleted')->exists())->toBeTrue();

    $this->actingAs($user, 'staff')
        ->deleteJson("/api/v1/admin/content/inspiration/{$created['id']}")
        ->assertNotFound()
        ->assertJsonPath('message', 'Item not found.');
});

it('validates inspiration items with the console messages', function (array $o, string $field, string $message) {
    $this->actingAs(catalogAdmin(), 'staff')
        ->postJson('/api/v1/admin/content/inspiration', inspirationBody($o))
        ->assertUnprocessable()
        ->assertJsonPath('message', $message)
        ->assertJsonPath("errors.{$field}.0", $message);
})->with([
    'no title' => [['title' => ' '], 'title', 'Title and image are required.'],
    'no image' => [['imageUrl' => null], 'imageUrl', 'Title and image are required.'],
    'no credit' => [['credit' => ''], 'credit', 'Record the image licence or source.'],
    'unknown service' => [['serviceCategoryIds' => ['juggling']], 'serviceCategoryIds', 'Unknown service: juggling.'],
    'unknown event' => [['eventCategoryIds' => ['moon_landing']], 'eventCategoryIds', 'Unknown event type: moon_landing.'],
    'not https' => [['imageUrl' => 'ftp://x.example.com/a.jpg'], 'imageUrl', 'Use an https:// image address or an uploaded image.'],
]);

it('needs content.manage to change content', function () {
    $user = catalogStaff(['catalog.manage']);
    $item = InspirationItem::query()->firstOrFail();

    $this->actingAs($user, 'staff')->postJson('/api/v1/admin/content/inspiration', inspirationBody())->assertForbidden();
    $this->actingAs($user, 'staff')->putJson("/api/v1/admin/content/inspiration/{$item->id}", inspirationBody())->assertForbidden();
    $this->actingAs($user, 'staff')->deleteJson("/api/v1/admin/content/inspiration/{$item->id}")->assertForbidden();
    $this->actingAs($user, 'staff')->postJson('/api/v1/admin/content/home', ['kind' => 'announcement', 'title' => 'Hi'])->assertForbidden();
    $this->actingAs($user, 'staff')->postJson('/api/v1/admin/content/faqs', ['question' => 'Q?', 'answer' => 'A.'])->assertForbidden();
});

// ------------------------------------------------------------------ home blocks

it('lists, creates and updates home blocks', function () {
    $user = catalogStaff(['content.manage']);

    $list = $this->actingAs($user, 'staff')->getJson('/api/v1/admin/content/home')->assertOk()->json('data');
    expect($list)->toHaveCount(7)
        ->and($list[0])->toMatchArray(['kind' => 'hero_banner', 'title' => 'Plan your wedding with one team', 'sortOrder' => 1, 'startsOn' => null]);

    $block = $this->actingAs($user, 'staff')
        ->postJson('/api/v1/admin/content/home', [
            'kind' => 'promotion',
            'title' => 'Onam offer',
            'body' => 'Free payasam counter.',
            'linkTarget' => '/events/new',
            'active' => true,
            'sortOrder' => 8,
            'startsOn' => '2027-08-20',
            'endsOn' => '2027-09-05',
        ])
        ->assertCreated()
        ->assertJsonPath('data.kind', 'promotion')
        ->assertJsonPath('data.startsOn', '2027-08-20')
        ->assertJsonPath('data.imageUrl', null)
        ->json('data');

    $this->actingAs($user, 'staff')
        ->putJson("/api/v1/admin/content/home/{$block['id']}", ['kind' => 'promotion', 'title' => 'Onam offer', 'active' => false])
        ->assertOk()
        ->assertJsonPath('data.active', false)
        ->assertJsonPath('data.startsOn', null)
        ->assertJsonPath('data.version', 2);

    $afters = AuditLog::query()->where('action', 'content.home_saved')->where('entity_id', $block['id'])->get()->map(fn (AuditLog $l) => $l->after)->all();
    expect($afters)->toHaveCount(2)->toContain(['active' => true], ['active' => false]);
});

it('validates home blocks', function (array $body, string $field, string $message) {
    $this->actingAs(catalogAdmin(), 'staff')
        ->postJson('/api/v1/admin/content/home', $body)
        ->assertUnprocessable()
        ->assertJsonPath("errors.{$field}.0", $message);
})->with([
    'blank title' => [['kind' => 'announcement', 'title' => ''], 'title', 'Title is required.'],
    'bad kind' => [['kind' => 'popup', 'title' => 'Hi'], 'kind', 'Choose one of: hero_banner, featured_events, featured_services, inspiration, promotion, care_info, announcement.'],
    'dates' => [['kind' => 'promotion', 'title' => 'Hi', 'startsOn' => '2027-02-10', 'endsOn' => '2027-02-01'], 'endsOn', 'End date is before start date.'],
    'date format' => [['kind' => 'promotion', 'title' => 'Hi', 'startsOn' => '10/02/2027'], 'startsOn', 'Use the format yyyy-MM-dd.'],
]);

it('returns 404 for an unknown home block', function () {
    $this->actingAs(catalogAdmin(), 'staff')
        ->putJson('/api/v1/admin/content/home/01KCJ6S0Z00000000000000099', ['kind' => 'announcement', 'title' => 'x'])
        ->assertNotFound();
});

// ------------------------------------------------------------------ FAQs

it('manages FAQs', function () {
    $user = catalogStaff(['content.manage']);

    expect($this->actingAs($user, 'staff')->getJson('/api/v1/admin/content/faqs')->assertOk()->json('data'))->toHaveCount(8);

    $faq = $this->actingAs($user, 'staff')
        ->postJson('/api/v1/admin/content/faqs', ['question' => 'Do you cover Kannur?', 'answer' => 'Yes.', 'sortOrder' => 3, 'published' => false])
        ->assertCreated()
        ->assertJsonPath('data.topic', 'General')
        ->assertJsonPath('data.published', false)
        ->json('data');

    $this->actingAs($user, 'staff')
        ->putJson("/api/v1/admin/content/faqs/{$faq['id']}", ['question' => 'Do you cover Kannur?', 'answer' => 'Yes, since 2027.', 'topic' => 'Coverage'], ['If-Unmodified-Since-Version' => '1'])
        ->assertOk()
        ->assertJsonPath('data.answer', 'Yes, since 2027.')
        ->assertJsonPath('data.topic', 'Coverage')
        ->assertJsonPath('data.published', false)
        ->assertJsonPath('data.version', 2);

    $this->actingAs($user, 'staff')
        ->putJson("/api/v1/admin/content/faqs/{$faq['id']}", ['question' => 'Q', 'answer' => 'A'], ['If-Unmodified-Since-Version' => '1'])
        ->assertStatus(409);

    $this->actingAs($user, 'staff')->deleteJson("/api/v1/admin/content/faqs/{$faq['id']}")->assertNoContent();
    expect(Faq::query()->find($faq['id']))->toBeNull()
        ->and(AuditLog::query()->where('action', 'content.faq_saved')->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'content.faq_deleted')->count())->toBe(1);
});

it('requires a question and an answer', function () {
    $this->actingAs(catalogAdmin(), 'staff')
        ->postJson('/api/v1/admin/content/faqs', ['question' => ' ', 'answer' => null])
        ->assertUnprocessable()
        ->assertJsonPath('errors.question.0', 'Question is required.')
        ->assertJsonPath('errors.answer.0', 'Answer is required.');
});

it('keeps seeded content ids stable', function () {
    expect(HomeContentBlock::query()->orderBy('sort_order')->value('id'))->toBe('01KCJ6S0H00000000000000001');
});
