<?php

declare(strict_types=1);

namespace App\Modules\Content\Http\Public;

use App\Modules\Content\Domain\PublicImage;
use App\Modules\Content\Models\InspirationItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `InspirationPublic` (spec § 3.2): superset for both apps. `serviceCategoryId`
 * is transitional for the mobile model, which holds a single id.
 *
 * @property InspirationItem $resource
 */
final class InspirationPublicResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $i = $this->resource;

        return [
            'id' => $i->id,
            'title' => $i->title,
            'description' => $i->description,
            'imageUrl' => PublicImage::present($i->image_url),
            'category' => $i->category,
            'tags' => $i->tags,
            'serviceCategoryIds' => $i->service_category_ids,
            'eventCategoryIds' => $i->event_category_ids,
            'serviceCategoryId' => $i->service_category_ids[0] ?? null,
            'credit' => $i->credit,
            'featured' => $i->featured,
            'sortOrder' => $i->sort_order,
        ];
    }
}
