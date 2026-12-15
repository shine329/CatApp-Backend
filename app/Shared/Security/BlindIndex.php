<?php

declare(strict_types=1);

namespace App\Shared\Security;

use RuntimeException;

/**
 * Keyed hash for looking up encrypted values (design § 8: "blind-index hashes
 * for lookup"). Uses BLIND_INDEX_KEY, falling back to APP_KEY.
 */
final class BlindIndex
{
    public static function hash(string $value): string
    {
        return hash_hmac('sha256', $value, self::key());
    }

    private static function key(): string
    {
        $key = config('catapp.blind_index_key') ?: config('app.key');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('Set BLIND_INDEX_KEY or APP_KEY.');
        }

        return $key;
    }
}
