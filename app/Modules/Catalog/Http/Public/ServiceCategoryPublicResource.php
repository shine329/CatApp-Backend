<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Public;

use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Content\Domain\PublicImage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `ServiceCategoryPublic` (spec § 2.3). `eventCategoryIds` lists active event
 * types only.
 *
 * @property ServiceCategory $resource
 */
final class ServiceCategoryPublicResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $s = $this->resource;

        return [
            'id' => $s->id,
            'name' => $s->name,
            'description' => $s->description,
            'iconKey' => $s->icon_key,
            'imageUrl' => PublicImage::present($s->image_url),
            'formSchemaId' => $s->form_schema_key,
            'parentId' => $s->parent_id,
            'eventCategoryIds' => $s->eventCategories
                ->filter(fn (EventCategory $e): bool => $e->active)
                ->map(fn (EventCategory $e): string => $e->id)
                ->values()
                ->all(),
            'sortOrder' => $s->sort_order,
            'active' => $s->active,
        ];
    }
}
