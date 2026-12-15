<?php

declare(strict_types=1);

namespace App\Modules\Events\Support;

use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\ServiceCategory;

/** Display names of catalogue entries, falling back to the id (mock `serviceName`). */
final class CatalogNames
{
    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public static function services(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var array<string, string> $names */
        $names = ServiceCategory::query()->whereIn('id', array_values(array_unique($ids)))->get()
            ->mapWithKeys(fn (ServiceCategory $c): array => [$c->id => $c->name])->all();

        return $names;
    }

    public static function service(string $id): string
    {
        return self::services([$id])[$id] ?? $id;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public static function eventCategories(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var array<string, string> $names */
        $names = EventCategory::query()->whereIn('id', array_values(array_unique($ids)))->get()
            ->mapWithKeys(fn (EventCategory $c): array => [$c->id => $c->name])->all();

        return $names;
    }
}
