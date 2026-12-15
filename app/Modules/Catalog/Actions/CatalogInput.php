<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Domain\Slug;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/** Small input helpers shared by the catalogue and content Actions. */
final class CatalogInput
{
    /** Trimmed text; blank → null. */
    public static function text(mixed $v): ?string
    {
        if (! is_string($v)) {
            return null;
        }
        $v = trim($v);

        return $v === '' ? null : $v;
    }

    /**
     * Trimmed, non-blank, de-duplicated ids in their original order.
     *
     * @return list<string>
     */
    public static function idList(mixed $v): array
    {
        if (! is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $item) {
            $item = self::text($item);
            if ($item !== null && ! in_array($item, $out, true)) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** A new slug id: the one given (validated) or one derived from the name. */
    public static function newId(mixed $given, string $name): string
    {
        $given = self::text($given);
        if ($given !== null) {
            if (! Slug::isValid($given)) {
                throw ValidationException::withMessages(['id' => ['Use lower-case letters, numbers and _ for the id (at most 64).']]);
            }

            return $given;
        }

        $id = Slug::derive($name);
        if ($id === '') {
            throw ValidationException::withMessages(['name' => ['The name needs at least one letter or number.']]);
        }

        return $id;
    }

    /**
     * Returns fn(inputKey, column, default): the sent value, else the stored
     * value (update), else the default (create).
     *
     * @param  array<string, mixed>  $input
     * @return Closure(string, string, mixed): mixed
     */
    public static function keeper(array $input, Model $model): Closure
    {
        return fn (string $key, string $column, mixed $default): mixed => array_key_exists($key, $input) && $input[$key] !== null
            ? $input[$key]
            : ($model->exists ? $model->getAttribute($column) : $default);
    }
}
