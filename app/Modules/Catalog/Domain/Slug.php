<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

/**
 * Catalogue ids are slugs (`wedding`, `sound_lighting`). Derived from a name
 * as the console mock does (`saveEventCategory`): lower-case, every run of
 * characters other than a–z and 0–9 becomes `_`, leading/trailing `_` trimmed.
 */
final class Slug
{
    public const MAX_LENGTH = 64;

    public const PATTERN = '/^[a-z0-9][a-z0-9_]*$/';

    public static function derive(string $name): string
    {
        $slug = preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($name)) ?? '';
        $slug = trim($slug, '_');

        return rtrim(substr($slug, 0, self::MAX_LENGTH), '_');
    }

    public static function isValid(string $id): bool
    {
        return strlen($id) <= self::MAX_LENGTH && preg_match(self::PATTERN, $id) === 1;
    }
}
