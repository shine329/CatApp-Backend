<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Admin;

use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Content\Domain\PublicImage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Console `EventCategory` (catapp-admin core/models/catalog.ts) plus the new
 * `isCustom`, `questionsSchemaKey` and `version`. Load `recommendedServices`.
 *
 * @property EventCategory $resource
 */
final class EventCategoryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $c = $this->resource;

        return [
            'id' => $c->id,
            'name' => $c->name,
            'description' => $c->description,
            'coverImageUrl' => PublicImage::present($c->cover_image_url),
            'iconKey' => $c->icon_key,
            'recommendedServiceIds' => $c->recommendedServiceIds(),
            'sortOrder' => $c->sort_order,
            'active' => $c->active,
            'isCustom' => $c->is_custom,
            'questionsSchemaKey' => $c->questions_schema_key,
            'version' => $c->version,
        ];
    }
}
