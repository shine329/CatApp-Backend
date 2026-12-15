<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Admin;

use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Content\Domain\PublicImage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Console `ServiceCategory` plus `version`. Load `eventCategories`.
 *
 * @property ServiceCategory $resource
 */
final class ServiceCategoryResource extends JsonResource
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
            'parentId' => $s->parent_id,
            'formSchemaId' => $s->form_schema_key,
            'eventCategoryIds' => $s->eventCategoryIds(),
            'sortOrder' => $s->sort_order,
            'active' => $s->active,
            'version' => $s->version,
        ];
    }
}
