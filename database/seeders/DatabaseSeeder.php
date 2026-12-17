<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Quotations\Database\Seeders\CommissionRuleSeeder;
use Illuminate\Database\Seeder;

/**
 * Reference data. There are no demo accounts in the backend (design § 8);
 * create console users with `php artisan catapp:create-user`.
 *
 * `php artisan db:seed --class=DemoDataSeeder` (staging/demo only) adds sample
 * records ported from the console mock, when that seeder exists.
 */
final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RolesSeeder::class);

        // Module reference data, in dependency order. Each class is optional
        // until its module lands.
        foreach (['CatalogSeeder', 'ContentSeeder'] as $name) {
            $class = __NAMESPACE__.'\\'.$name;
            if (class_exists($class)) {
                $this->call($class);
            }
        }

        // Starting commission rules (M2 decision 3): inserted only while the table is empty.
        $this->call(CommissionRuleSeeder::class);
    }
}
