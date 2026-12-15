<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http;

/**
 * Laravel's `boolean` / `integer` rules accept "1", "true", "5"…; the Actions
 * expect real types. Only keys present in the input are touched.
 */
final class InputCasts
{
    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $bools
     * @param  list<string>  $ints
     * @return array<string, mixed>
     */
    public static function apply(array $input, array $bools = [], array $ints = []): array
    {
        foreach ($bools as $key) {
            if (isset($input[$key])) {
                $input[$key] = filter_var($input[$key], FILTER_VALIDATE_BOOL);
            }
        }
        foreach ($ints as $key) {
            if (isset($input[$key])) {
                $input[$key] = (int) $input[$key];
            }
        }

        return $input;
    }
}
