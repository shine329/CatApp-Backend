<?php

declare(strict_types=1);

namespace App\Modules\Content\Http\Admin;

use App\Modules\Content\Domain\PublicImage;
use App\Modules\Content\Models\InspirationItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Console `InspirationItem` plus `eventCategoryIds` and `version`.
 *
 * @property InspirationItem $resource
 */
final class InspirationItemResource extends JsonResource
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
            'published' => $i->published,
            'featured' => $i->featured,
            'sortOrder' => $i->sort_order,
            'credit' => $i->credit,
            'version' => $i->version,
        ];
    }
}
