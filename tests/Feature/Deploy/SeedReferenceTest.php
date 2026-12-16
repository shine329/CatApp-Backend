<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Content\Models\Faq;
use App\Modules\Identity\Models\Role;

it('fills an empty database with roles, catalogue and content', function () {
    EventCategory::query()->delete();
    Faq::query()->delete();

    $this->artisan('catapp:seed-reference')->assertSuccessful();

    expect(Role::query()->count())->toBe(6)
        ->and(EventCategory::query()->count())->toBeGreaterThan(0)
        ->and(Faq::query()->count())->toBeGreaterThan(0);
});

it('clears a cached empty public catalogue after seeding it', function () {
    EventCategory::query()->delete();
    ServiceCategory::query()->delete();

    $this->getJson('/api/v1/public/catalog/event-categories')->assertOk()->assertJsonCount(0, 'data');

    $this->artisan('catapp:seed-reference')->assertSuccessful();

    expect(count($this->getJson('/api/v1/public/catalog/event-categories')->assertOk()->json('data')))
        ->toBeGreaterThan(0);
});

it('never overwrites catalogue or content that staff changed', function () {
    $this->artisan('catapp:seed-reference')->assertSuccessful();

    $category = EventCategory::query()->orderBy('id')->firstOrFail();
    $category->name = 'Renamed by staff';
    $category->save();

    $faq = Faq::query()->firstOrFail();
    $faq->question = 'Edited by staff?';
    $faq->save();

    $this->artisan('catapp:seed-reference')->assertSuccessful();

    expect($category->fresh()?->name)->toBe('Renamed by staff')
        ->and($faq->fresh()?->question)->toBe('Edited by staff?');
});
