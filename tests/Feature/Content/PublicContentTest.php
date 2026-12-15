<?php

declare(strict_types=1);

use App\Modules\Content\Models\Faq;
use App\Modules\Content\Models\HomeContentBlock;
use App\Modules\Content\Models\InspirationItem;
use Illuminate\Support\Carbon;

beforeEach(function () {
    contentSeed();
});

it('serves active home blocks inside their date window, in sort order', function () {
    // 14 Dec 2026, 20:00 UTC = 15 Dec 01:30 IST: "today" is the IST date.
    Carbon::setTestNow(Carbon::parse('2026-12-14T20:00:00Z'));

    $make = fn (string $title, ?string $from, ?string $to, int $order) => HomeContentBlock::query()->create([
        'kind' => 'announcement', 'title' => $title, 'active' => true, 'sort_order' => $order, 'starts_on' => $from, 'ends_on' => $to,
    ]);
    $make('Starts today (IST)', '2026-12-15', null, 10);
    $make('Ended yesterday (IST)', null, '2026-12-14', 11);
    $make('Ends today', '2026-12-01', '2026-12-15', 12);
    $make('Starts tomorrow', '2026-12-16', null, 13);

    $data = $this->getJson('/api/v1/public/content/home')->assertOk()->json('data');
    $titles = array_column($data, 'title');

    expect($titles)->toBe([
        'Plan your wedding with one team', 'Popular events', 'Most requested services', 'Ideas for your event',
        'Talk to CatApp care', 'Now serving Kozhikode and Kannur', 'Starts today (IST)', 'Ends today',
    ])
        ->and($data[1])->toMatchArray(['kind' => 'featured_events', 'body' => 'wedding,reception,birthday,corporate'])
        ->and($data[0])->not->toHaveKey('version');

    Carbon::setTestNow();
});

it('serves published inspiration only, featured first, unpaginated', function () {
    InspirationItem::query()->where('sort_order', 5)->update(['published' => false]);

    $res = $this->getJson('/api/v1/public/content/inspiration?per_page=10')->assertOk();
    $data = $res->json('data');

    expect($data)->toHaveCount(31)
        ->and($res->json())->not->toHaveKey('meta')
        ->and(array_column(array_slice($data, 0, 4), 'featured'))->toBe([true, true, true, true])
        ->and(array_column($data, 'title'))->not->toContain('Celebration cake table')
        ->and($data[0])->toMatchArray([
            'title' => 'Ivory and gold mandap',
            'category' => 'Wedding themes',
            'serviceCategoryIds' => ['decoration'],
            'serviceCategoryId' => 'decoration',
            'eventCategoryIds' => ['wedding'],
        ])
        ->and($data[0])->not->toHaveKey('published');
});

it('serves published FAQs by topic and order', function () {
    Faq::query()->where('topic', 'Payments')->update(['published' => false]);

    $res = $this->get('/api/v1/public/support/faqs')->assertOk();
    $data = $res->json('data');

    expect($data)->toHaveCount(7)
        ->and(array_values(array_unique(array_column($data, 'topic'))))->toBe(['Bookings', 'Collaboration', 'Getting started', 'Quotations'])
        ->and($data[2])->toMatchArray(['question' => 'How does CatApp work?', 'topic' => 'Getting started', 'sortOrder' => 1])
        ->and(array_keys($data[0]))->toBe(['id', 'question', 'answer', 'topic', 'sortOrder']);

    $etag = $res->headers->get('ETag');
    $this->get('/api/v1/public/support/faqs', ['If-None-Match' => $etag])->assertStatus(304);
});
