<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Admin;

use App\Modules\Catalog\Models\FormSchema;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Console `DynamicFormSchema`: `id` is the schema key; every field, inactive
 * ones included.
 *
 * @property FormSchema $resource
 */
final class FormSchemaResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $f = $this->resource;

        return [
            'id' => $f->schema_key,
            'title' => $f->title,
            'version' => $f->version,
            'status' => $f->status->value,
            'fields' => $f->fields,
            'publishedAt' => $f->published_at?->toIso8601ZuluString(),
            'publishedBy' => $f->published_by_name,
        ];
    }
}
