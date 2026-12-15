<?php

declare(strict_types=1);

namespace App\Modules\Events\Support;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use stdClass;

/**
 * A jsonb object column (answers keyed by field id, filter params): read as
 * an associative array, written so that an empty map stays `{}` rather than
 * becoming the JSON array `[]`.
 *
 * @implements CastsAttributes<array<string, mixed>, array<string, mixed>>
 */
final class JsonObject implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        /** @var array<string, mixed> $out */
        $out = is_array($decoded) ? $decoded : [];

        return $out;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        $value = is_array($value) && $value !== [] ? $value : new stdClass;

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * `{}` for an empty map in API output.
     *
     * @param  array<array-key, mixed>  $map
     * @return array<array-key, mixed>|stdClass
     */
    public static function out(array $map): array|stdClass
    {
        return $map === [] ? new stdClass : $map;
    }
}
