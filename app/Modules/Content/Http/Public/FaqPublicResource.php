<?php

declare(strict_types=1);

namespace App\Modules\Content\Http\Public;

use App\Modules\Content\Models\Faq;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public FAQ (spec § 3.2): `{ id, question, answer, topic, sortOrder }`.
 *
 * @property Faq $resource
 */
final class FaqPublicResource extends JsonResource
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
        ];
    }
}
