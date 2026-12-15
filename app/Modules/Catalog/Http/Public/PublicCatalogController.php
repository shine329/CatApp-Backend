<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Public;

use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Catalog\Support\CacheableJson;
use App\Modules\Catalog\Support\PublicCatalogCache;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Signed-out catalogue for both apps (spec § 2.3): active categories only,
 * sorted by sort order then id; latest published form versions with inactive
 * fields removed. Responses are cached server-side until the next catalogue
 * write and carry `Cache-Control: public, max-age=300` plus an `ETag`.
 */
final class PublicCatalogController
{
    /** `GET /public/catalog/event-categories` */
    public function eventCategories(Request $request): Response
    {
        $payload = PublicCatalogCache::remember(PublicCatalogCache::EVENT_CATEGORIES, function () use ($request): array {
            $rows = EventCategory::query()
                ->where('active', true)
                ->with('recommendedServices')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            $keys = array_values(array_unique(array_filter($rows->pluck('questions_schema_key')->all(), 'is_string')));
            $questions = $keys === [] ? [] : FormSchema::latestPublishedByKey($keys);

            return $rows->map(fn (EventCategory $c): array => (new EventCategoryPublicResource(
                $c,
                $c->questions_schema_key !== null ? ($questions[$c->questions_schema_key] ?? null) : null,
            ))->toArray($request))->all();
        });

        return CacheableJson::respond($request, $payload);
    }

    /** `GET /public/catalog/service-categories` */
    public function serviceCategories(Request $request): Response
    {
        $payload = PublicCatalogCache::remember(PublicCatalogCache::SERVICE_CATEGORIES, function () use ($request): array {
            return ServiceCategory::query()
                ->where('active', true)
                ->with('eventCategories')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(fn (ServiceCategory $s): array => (new ServiceCategoryPublicResource($s))->toArray($request))
                ->all();
        });

        return CacheableJson::respond($request, $payload);
    }

    /**
     * `GET /public/catalog/form-schemas` — a list (the mobile app builds the
     * map itself), one entry per key with a published version.
     */
    public function formSchemas(Request $request): Response
    {
        $payload = PublicCatalogCache::remember(PublicCatalogCache::FORM_SCHEMAS, function () use ($request): array {
            return array_values(array_map(
                fn (FormSchema $f): array => (new FormSchemaPublicResource($f))->toArray($request),
                FormSchema::latestPublishedByKey(),
            ));
        });

        return CacheableJson::respond($request, $payload);
    }
}
