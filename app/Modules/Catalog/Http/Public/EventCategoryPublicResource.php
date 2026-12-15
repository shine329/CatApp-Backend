<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Public;

use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Content\Domain\PublicImage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `EventCategoryPublic` (spec § 2.3): one superset shape for both apps.
 * `recommendedServiceIds` lists active services only; `questions` is the
 * latest published version of the category's question form, or null.
 *
 * @property EventCategory $resource
 */
final class EventCategoryPublicResource extends JsonResource
{
    public function __construct(EventCategory $resource, private readonly ?FormSchema $questions)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $c = $this->resource;
        $services = $c->recommendedServices
            ->filter(fn (ServiceCategory $s): bool => $s->active)
            ->map(fn (ServiceCategory $s): string => $s->id)
            ->values()
            ->all();

        return [
            'id' => $c->id,
            'name' => $c->name,
            'description' => $c->description,
            'coverImageUrl' => PublicImage::present($c->cover_image_url),
            'iconKey' => $c->icon_key,
            'recommendedServiceIds' => $services,
            'sortOrder' => $c->sort_order,
            'active' => $c->active,
            'isCustom' => $c->is_custom,
            'questions' => $this->questions !== null ? (new FormSchemaPublicResource($this->questions))->toArray($request) : null,
        ];
    }
}
