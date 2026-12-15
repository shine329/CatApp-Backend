<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Catalog\Domain\Slug;
use App\Modules\Catalog\Http\ExpectedVersion;
use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Catalog\Support\PublicCatalogCache;
use App\Modules\Content\Domain\PublicImage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /admin/catalog/event-categories` (create) and `PUT …/{id}` (update),
 * spec § 2.4, mock `saveEventCategory` (split into create and update).
 *
 *   - name required ("Name is required.");
 *   - create: id given (a slug) or derived from the name; an existing id → 409;
 *   - every recommended service exists; the questions form key has a row;
 *   - cover image: https:// URL or a shared content upload (§ 3.4);
 *   - on update, keys the client did not send keep their stored value (the
 *     console has no editor for isCustom / questionsSchemaKey yet);
 *   - audit catalog.event_category_created / _updated with the whole record.
 */
final class SaveEventCategory
{
    /**
     * @param  array<string, mixed>  $input  validated request (camelCase keys; absent = not sent)
     */
    public function __invoke(?string $existingId, array $input, ?int $expectedVersion = null): EventCategory
    {
        $name = trim(is_string($input['name'] ?? null) ? $input['name'] : '');
        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['Name is required.']]);
        }

        $services = array_key_exists('recommendedServiceIds', $input) ? CatalogInput::idList($input['recommendedServiceIds']) : null;
        if ($services !== null) {
            $unknown = array_values(array_diff($services, ServiceCategory::query()->whereIn('id', $services)->pluck('id')->all()));
            if ($unknown !== []) {
                throw ValidationException::withMessages(['recommendedServiceIds' => ['Unknown service: '.implode(', ', $unknown).'.']]);
            }
        }

        $hasQuestions = array_key_exists('questionsSchemaKey', $input);
        $questionsKey = CatalogInput::text($input['questionsSchemaKey'] ?? null);
        if ($questionsKey !== null && ! FormSchema::query()->where('schema_key', $questionsKey)->exists()) {
            throw ValidationException::withMessages(['questionsSchemaKey' => ['There is no form with this key.']]);
        }

        $cover = array_key_exists('coverImageUrl', $input)
            ? PublicImage::normalize(CatalogInput::text($input['coverImageUrl']), 'coverImageUrl')
            : null;

        try {
            return DB::transaction(function () use ($existingId, $input, $name, $services, $hasQuestions, $questionsKey, $cover, $expectedVersion): EventCategory {
                if ($existingId !== null) {
                    $category = EventCategory::query()->lockForUpdate()->find($existingId);
                    if ($category === null) {
                        throw new HttpException(404, 'Event category not found.');
                    }
                    ExpectedVersion::assert($expectedVersion, $category->version);
                    $category->load('recommendedServices');
                    $before = self::snapshot($category);
                } else {
                    $category = new EventCategory;
                    $category->id = CatalogInput::newId($input['id'] ?? null, $name);
                    if (EventCategory::query()->whereKey($category->id)->exists()) {
                        throw new HttpException(409, 'This id is already in use.');
                    }
                    $before = null;
                }

                $keep = CatalogInput::keeper($input, $category);
                $category->fill([
                    'name' => $name,
                    'description' => CatalogInput::text($input['description'] ?? null) ?? '',
                    'cover_image_url' => $cover ?? ($category->exists ? $category->cover_image_url : ''),
                    'icon_key' => CatalogInput::text($input['iconKey'] ?? null) ?? ($category->exists ? $category->icon_key : 'event'),
                    'sort_order' => $keep('sortOrder', 'sort_order', 0),
                    'active' => $keep('active', 'active', true),
                    'is_custom' => $keep('isCustom', 'is_custom', false),
                    'questions_schema_key' => $hasQuestions ? $questionsKey : ($category->exists ? $category->questions_schema_key : null),
                ]);

                $current = $category->exists ? $category->recommendedServiceIds() : [];
                $services ??= $current;
                // A change to the links alone is still a change: bump the version.
                if ($category->exists && ! $category->isDirty() && $services !== $current) {
                    $category->version = $category->version + 1; // HasVersion sets the same value
                }
                $category->save();

                $sync = [];
                foreach ($services as $i => $serviceId) {
                    $sync[$serviceId] = ['sort_order' => $i + 1];
                }
                $category->recommendedServices()->sync($sync);
                $category->load('recommendedServices');

                Audit::record(
                    $before === null ? 'catalog.event_category_created' : 'catalog.event_category_updated',
                    $category,
                    before: $before,
                    after: self::snapshot($category),
                    entityLabel: $category->name,
                );
                PublicCatalogCache::flushAfterCommit();

                return $category;
            });
        } catch (UniqueConstraintViolationException) {
            throw new HttpException(409, 'This id is already in use.');
        }
    }

    /** @return array<string, mixed> */
    public static function snapshot(EventCategory $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'description' => $c->description,
            'coverImageUrl' => $c->cover_image_url,
            'iconKey' => $c->icon_key,
            'recommendedServiceIds' => $c->recommendedServiceIds(),
            'sortOrder' => $c->sort_order,
            'active' => $c->active,
            'isCustom' => $c->is_custom,
            'questionsSchemaKey' => $c->questions_schema_key,
        ];
    }
}
