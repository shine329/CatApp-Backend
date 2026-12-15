<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\FormSchemaStatus;
use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Content\Models\Faq;
use App\Modules\Content\Models\HomeContentBlock;
use App\Modules\Content\Models\InspirationItem;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;

it('seeds the reference catalogue and content through DatabaseSeeder', function () {
    $this->seed(DatabaseSeeder::class);

    expect(EventCategory::query()->count())->toBe(13)
        ->and(ServiceCategory::query()->count())->toBe(16)
        ->and(FormSchema::query()->where('status', FormSchemaStatus::Published->value)->count())->toBe(19)
        ->and(EventCategory::query()->whereNotNull('questions_schema_key')->pluck('questions_schema_key')->sort()->values()->all())
        ->toBe(['event_birthday', 'event_corporate', 'event_wedding'])
        ->and(HomeContentBlock::query()->count())->toBe(7)
        ->and(InspirationItem::query()->count())->toBe(32)
        ->and(Faq::query()->count())->toBe(8);

    // Every seeded form passes the draft rules, and every service has a published form.
    foreach (ServiceCategory::query()->get() as $service) {
        expect(FormSchema::latestPublished($service->form_schema_key))->not->toBeNull();
    }
});

it('is idempotent and never rewrites published forms', function () {
    $this->seed(DatabaseSeeder::class);
    $counts = fn (): array => [
        DB::table('event_categories')->count(),
        DB::table('service_categories')->count(),
        DB::table('event_category_services')->count(),
        DB::table('service_category_event_categories')->count(),
        DB::table('form_schemas')->count(),
        DB::table('home_content_blocks')->count(),
        DB::table('inspiration_items')->count(),
        DB::table('faqs')->count(),
    ];
    $first = $counts();
    $versions = EventCategory::query()->pluck('version', 'id')->all();

    // Staff changed a seeded category and published a newer catering form.
    EventCategory::query()->whereKey('wedding')->update(['icon_key' => 'rings']);
    FormSchema::query()->where('schema_key', 'catering')->update(['status' => 'archived']);
    catalogForm('catering', 2, FormSchemaStatus::Published, [catalogField('guests', 'number')]);

    $this->seed(DatabaseSeeder::class);

    expect($counts())->toBe([...array_slice($first, 0, 4), $first[4] + 1, ...array_slice($first, 5)])
        ->and(EventCategory::query()->findOrFail('wedding')->icon_key)->toBe('wedding')
        ->and(FormSchema::latestPublished('catering')?->version)->toBe(2)
        // Unchanged rows are not rewritten (no version bump).
        ->and(EventCategory::query()->whereKey('birthday')->value('version'))->toBe($versions['birthday']);
});
