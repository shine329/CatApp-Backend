<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Catalog\Domain\FormSchemaStatus;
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
 * `POST /admin/catalog/service-categories` and `PUT …/{id}` (spec § 2.4,
 * mock `saveServiceCategory`):
 *
 *   - name required; id given or derived; an existing id → 409;
 *   - `formSchemaId` defaults to the id; when no form exists for that key a
 *     draft v1 `{title: name, fields: []}` is created (no published form until
 *     someone publishes one);
 *   - `parentId` exists, is not the service itself and does not create a loop;
 *   - every `eventCategoryIds` entry exists;
 *   - audit catalog.service_category_created / _updated.
 */
final class SaveServiceCategory
{
    /**
     * @param  array<string, mixed>  $input  validated request (camelCase keys; absent = not sent)
     */
    public function __invoke(?string $existingId, array $input, ?int $expectedVersion = null): ServiceCategory
    {
        $name = trim(is_string($input['name'] ?? null) ? $input['name'] : '');
        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['Name is required.']]);
        }

        $events = array_key_exists('eventCategoryIds', $input) ? CatalogInput::idList($input['eventCategoryIds']) : null;
        if ($events !== null) {
            $unknown = array_values(array_diff($events, EventCategory::query()->whereIn('id', $events)->pluck('id')->all()));
            if ($unknown !== []) {
                throw ValidationException::withMessages(['eventCategoryIds' => ['Unknown event type: '.implode(', ', $unknown).'.']]);
            }
        }

        $formKey = CatalogInput::text($input['formSchemaId'] ?? null);
        if ($formKey !== null && ! Slug::isValid($formKey)) {
            throw ValidationException::withMessages(['formSchemaId' => ['Use lower-case letters, numbers and _ for the form key (at most 64).']]);
        }

        $image = array_key_exists('imageUrl', $input)
            ? PublicImage::normalize(CatalogInput::text($input['imageUrl']), 'imageUrl')
            : null;

        try {
            return DB::transaction(function () use ($existingId, $input, $name, $events, $formKey, $image, $expectedVersion): ServiceCategory {
                if ($existingId !== null) {
                    $service = ServiceCategory::query()->lockForUpdate()->find($existingId);
                    if ($service === null) {
                        throw new HttpException(404, 'Service category not found.');
                    }
                    ExpectedVersion::assert($expectedVersion, $service->version);
                    $service->load('eventCategories');
                    $before = self::snapshot($service);
                } else {
                    $service = new ServiceCategory;
                    $service->id = CatalogInput::newId($input['id'] ?? null, $name);
                    if (ServiceCategory::query()->whereKey($service->id)->exists()) {
                        throw new HttpException(409, 'This id is already in use.');
                    }
                    $before = null;
                }

                $parentId = array_key_exists('parentId', $input)
                    ? CatalogInput::text($input['parentId'])
                    : ($service->exists ? $service->parent_id : null);
                self::assertParent($service->id, $parentId);

                $keep = CatalogInput::keeper($input, $service);
                $service->fill([
                    'name' => $name,
                    'description' => CatalogInput::text($input['description'] ?? null) ?? '',
                    'icon_key' => CatalogInput::text($input['iconKey'] ?? null) ?? ($service->exists ? $service->icon_key : 'service'),
                    'image_url' => $image ?? ($service->exists ? $service->image_url : ''),
                    'parent_id' => $parentId,
                    'form_schema_key' => $formKey ?? ($service->exists ? $service->form_schema_key : $service->id),
                    'sort_order' => $keep('sortOrder', 'sort_order', 0),
                    'active' => $keep('active', 'active', true),
                ]);

                $current = $service->exists ? $service->eventCategoryIds() : [];
                $events ??= $current;
                $sortedNew = $events;
                $sortedOld = $current;
                sort($sortedNew);
                sort($sortedOld);
                if ($service->exists && ! $service->isDirty() && $sortedNew !== $sortedOld) {
                    $service->version = $service->version + 1; // HasVersion sets the same value
                }
                $service->save();

                $service->eventCategories()->sync($events);
                $service->load('eventCategories');

                Audit::record(
                    $before === null ? 'catalog.service_category_created' : 'catalog.service_category_updated',
                    $service,
                    before: $before,
                    after: self::snapshot($service),
                    entityLabel: $service->name,
                );

                self::ensureForm($service);
                PublicCatalogCache::flushAfterCommit();

                return $service;
            });
        } catch (UniqueConstraintViolationException) {
            throw new HttpException(409, 'This id is already in use.');
        }
    }

    /** @return array<string, mixed> */
    public static function snapshot(ServiceCategory $s): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'description' => $s->description,
            'iconKey' => $s->icon_key,
            'imageUrl' => $s->image_url,
            'parentId' => $s->parent_id,
            'formSchemaId' => $s->form_schema_key,
            'eventCategoryIds' => $s->eventCategoryIds(),
            'sortOrder' => $s->sort_order,
            'active' => $s->active,
        ];
    }

    private static function assertParent(string $id, ?string $parentId): void
    {
        if ($parentId === null) {
            return;
        }
        if ($parentId === $id) {
            throw ValidationException::withMessages(['parentId' => ['A service cannot be its own parent.']]);
        }

        // Walk up from the new parent; meeting this service again would be a loop.
        $cursor = $parentId;
        $seen = [];
        while ($cursor !== null) {
            if ($cursor === $id) {
                throw ValidationException::withMessages(['parentId' => ['This parent would put the service inside itself.']]);
            }
            if (isset($seen[$cursor])) {
                break;
            }
            $seen[$cursor] = true;
            $row = ServiceCategory::query()->whereKey($cursor)->first(['id', 'parent_id']);
            if ($row === null) {
                if ($cursor === $parentId) {
                    throw ValidationException::withMessages(['parentId' => ['Choose an existing parent service.']]);
                }
                break;
            }
            $cursor = $row->parent_id;
        }
    }

    /** Mock: a service without any form for its key gets an empty draft v1. */
    private static function ensureForm(ServiceCategory $service): void
    {
        $key = $service->form_schema_key;
        if (FormSchema::query()->where('schema_key', $key)->exists()) {
            return;
        }

        $draft = FormSchema::query()->create([
            'schema_key' => $key,
            'version' => 1,
            'status' => FormSchemaStatus::Draft,
            'title' => $service->name,
            'fields' => [],
        ]);

        Audit::record('catalog.form_draft_created', $draft, after: ['title' => $draft->title, 'fields' => []], entityLabel: $draft->label());
    }
}
