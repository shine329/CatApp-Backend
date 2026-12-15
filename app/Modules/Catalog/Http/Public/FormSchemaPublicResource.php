<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Public;

use App\Modules\Catalog\Models\FormSchema;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `DynamicFormSchemaPublic` (spec § 2.3): a published version with its active
 * fields only, without `status` or the console-only `active` flag.
 *
 * @property FormSchema $resource
 */
final class FormSchemaPublicResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $f = $this->resource;
        $fields = array_map(function (array $field): array {
            unset($field['active']);

            return $field;
        }, $f->activeFields());

        return [
            'id' => $f->schema_key,
            'title' => $f->title,
            'version' => $f->version,
            'fields' => $fields,
        ];
    }
}
