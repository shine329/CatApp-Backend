<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\ComparesCastableAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Customer-visible text stored as jsonb `{"en": "…"}` (design § 6.2, spec
 * § 1.5). The API reads and writes plain strings in English; writing keeps any
 * other languages already stored, so `ml`/`hi` can be added later without a
 * migration.
 *
 * Cast as `LocalizedText::class.':nullable'` for a column that may be null.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final class LocalizedText implements CastsAttributes, ComparesCastableAttributes
{
    public const LOCALE = 'en';

    private readonly bool $nullable;

    public function __construct(string ...$options)
    {
        $this->nullable = in_array('nullable', $options, true);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return $this->nullable ? null : '';
        }

        $decoded = is_string($value) ? json_decode($value, true) : $value;
        if (! is_array($decoded)) {
            return $this->nullable ? null : '';
        }

        $text = $decoded[self::LOCALE] ?? null;

        return is_string($text) ? $text : ($this->nullable ? null : '');
    }

    /**
     * @param  mixed  $value  whatever was assigned to the attribute: Eloquent does
     *                        not enforce the declared `string|null`, so it is checked here
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null && $this->nullable) {
            return null;
        }
        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException("{$key} must be a string.");
        }

        $existing = $attributes[$key] ?? null;
        $map = is_string($existing) ? json_decode($existing, true) : null;
        $map = is_array($map) ? $map : [];
        $map[self::LOCALE] = $value ?? '';

        return json_encode($map, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Raw values are equal when they decode to the same map: PostgreSQL
     * re-formats jsonb, so a string comparison would mark every save dirty.
     */
    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool
    {
        return self::decode($firstValue) === self::decode($secondValue);
    }

    /** @return array<array-key, mixed>|null */
    private static function decode(mixed $raw): ?array
    {
        $map = is_string($raw) ? json_decode($raw, true) : $raw;
        if (! is_array($map)) {
            return null;
        }
        ksort($map);

        return $map;
    }
}
