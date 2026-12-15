<?php

declare(strict_types=1);

namespace App\Modules\Content\Http\Admin;

use App\Modules\Content\Domain\PublicImage;
use App\Modules\Content\Models\HomeContentBlock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Console `HomeContentBlock` (also the public shape, spec § 3.2) plus
 * `version` on the admin surface.
 *
 * @property HomeContentBlock $resource
 */
final class HomeContentBlockResource extends JsonResource
{
    public function __construct(HomeContentBlock $resource, private readonly bool $withVersion = true)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $b = $this->resource;
        $data = [
            'id' => $b->id,
            'kind' => $b->kind->value,
            'title' => $b->title,
            'body' => $b->body,
            'imageUrl' => PublicImage::present($b->image_url),
            'linkTarget' => $b->link_target,
            'active' => $b->active,
            'sortOrder' => $b->sort_order,
            'startsOn' => $b->starts_on?->toDateString(),
            'endsOn' => $b->ends_on?->toDateString(),
        ];
        if ($this->withVersion) {
            $data['version'] = $b->version;
        }

        return $data;
    }
}
