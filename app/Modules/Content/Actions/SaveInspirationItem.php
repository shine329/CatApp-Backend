<?php

declare(strict_types=1);

namespace App\Modules\Content\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Catalog\Actions\CatalogInput;
use App\Modules\Catalog\Http\ExpectedVersion;
use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Content\Domain\PublicImage;
use App\Modules\Content\Models\InspirationItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /admin/content/inspiration` and `PUT …/{id}` (spec § 3.3, mock
 * `saveInspiration`): title and image required, image licence/source
 * required; linked service and event types must exist. Audit
 * content.inspiration_saved `{published, featured}`.
 */
final class SaveInspirationItem
{
    /**
     * @param  array<string, mixed>  $input  validated request (camelCase keys)
     */
    public function __invoke(?string $id, array $input, ?int $expectedVersion = null): InspirationItem
    {
        $title = CatalogInput::text($input['title'] ?? null);
        $imageRaw = CatalogInput::text($input['imageUrl'] ?? null);
        if ($title === null || $imageRaw === null) {
            throw ValidationException::withMessages([$title === null ? 'title' : 'imageUrl' => ['Title and image are required.']]);
        }
        $credit = CatalogInput::text($input['credit'] ?? null);
        if ($credit === null) {
            throw ValidationException::withMessages(['credit' => ['Record the image licence or source.']]);
        }
        $image = PublicImage::normalize($imageRaw, 'imageUrl');

        $services = CatalogInput::idList($input['serviceCategoryIds'] ?? []);
        $unknown = array_values(array_diff($services, ServiceCategory::query()->whereIn('id', $services)->pluck('id')->all()));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['serviceCategoryIds' => ['Unknown service: '.implode(', ', $unknown).'.']]);
        }
        $events = CatalogInput::idList($input['eventCategoryIds'] ?? []);
        $unknown = array_values(array_diff($events, EventCategory::query()->whereIn('id', $events)->pluck('id')->all()));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['eventCategoryIds' => ['Unknown event type: '.implode(', ', $unknown).'.']]);
        }

        return DB::transaction(function () use ($id, $input, $title, $image, $credit, $services, $events, $expectedVersion): InspirationItem {
            if ($id !== null) {
                $item = InspirationItem::query()->lockForUpdate()->find($id);
                if ($item === null) {
                    throw new HttpException(404, 'Item not found.');
                }
                ExpectedVersion::assert($expectedVersion, $item->version);
            } else {
                $item = new InspirationItem;
            }

            $keep = CatalogInput::keeper($input, $item);
            $item->fill([
                'title' => $title,
                'description' => CatalogInput::text($input['description'] ?? null) ?? '',
                'image_url' => $image,
                'category' => CatalogInput::text($input['category'] ?? null) ?? '',
                'tags' => CatalogInput::idList($input['tags'] ?? []),
                'service_category_ids' => $services,
                'event_category_ids' => array_key_exists('eventCategoryIds', $input) ? $events : ($item->exists ? $item->event_category_ids : []),
                'published' => $keep('published', 'published', true),
                'featured' => $keep('featured', 'featured', false),
                'sort_order' => $keep('sortOrder', 'sort_order', 0),
                'credit' => $credit,
            ])->save();

            Audit::record('content.inspiration_saved', $item, after: ['published' => $item->published, 'featured' => $item->featured], entityLabel: $item->title);

            return $item;
        });
    }
}
