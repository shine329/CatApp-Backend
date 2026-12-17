<?php

use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Content\Models\Faq;
use App\Modules\Content\Models\HomeContentBlock;
use App\Modules\Content\Models\InspirationItem;
use App\Modules\Quotations\Database\Seeders\CommissionRuleSeeder;
use App\Modules\Quotations\Models\CommissionRule;
use App\Shared\Models\IdempotencyKey;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Design § 7: daily cleanup of expired idempotency keys (OTP/token cleanup follows).
Schedule::command('model:prune', ['--model' => [IdempotencyKey::class]])->daily();

/*
 * Deploy-safe reference data (runs on every Railway web start, docker/railway/start.sh).
 * Roles: missing ones are added; existing roles keep staff edits.
 * Catalogue, content and commission rules: loaded only while their tables are empty, so later
 * deploys never overwrite what staff changed. `db:seed` still forces a reset.
 */
Artisan::command('catapp:seed-reference', function (): int {
    $this->call('db:seed', ['--class' => RolesSeeder::class, '--force' => true]);

    if (EventCategory::query()->exists() || ServiceCategory::query()->exists()) {
        $this->components->info('Catalogue already present: left unchanged.');
    } else {
        $this->call('db:seed', ['--class' => CatalogSeeder::class, '--force' => true]);
    }

    if (HomeContentBlock::query()->exists() || InspirationItem::query()->exists() || Faq::query()->exists()) {
        $this->components->info('Content already present: left unchanged.');
    } else {
        $this->call('db:seed', ['--class' => ContentSeeder::class, '--force' => true]);
    }

    // After the catalogue: category rules need their service categories.
    if (CommissionRule::query()->exists()) {
        $this->components->info('Commission rules already present: left unchanged.');
    } else {
        $this->call('db:seed', ['--class' => CommissionRuleSeeder::class, '--force' => true]);
    }

    return 0;
})->purpose('Add missing roles, and the starting catalogue, content and commission rules when those are empty');
