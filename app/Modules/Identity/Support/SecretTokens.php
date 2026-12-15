<?php

declare(strict_types=1);

namespace App\Modules\Identity\Support;

/**
 * Random link tokens (invitations, password resets). The raw token only goes
 * into the email link; the database keeps its SHA-256.
 */
final class SecretTokens
{
    /** 48 random bytes → 64 URL-safe characters. */
    public static function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Cheap shape check before touching the database. */
    public static function looksValid(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{40,128}$/', $token) === 1;
    }
}
