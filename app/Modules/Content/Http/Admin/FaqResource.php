<?php

declare(strict_types=1);

namespace App\Modules\Content\Http\Admin;

use App\Modules\Content\Models\Faq;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Staff FAQ (spec § 3.3): the public shape plus `published` and `version`.
 *
 * @property Faq $resource
 */
final class FaqResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $f = $this->resource;

        return [
            'id' => $f->id,
            'question' => $f->question,
            'answer' => $f->answer,
            'topic' => $f->topic,
            'sortOrder' => $f->sort_order,
            'published' => $f->published,
            'version' => $f->version,
        ];
    }
}
