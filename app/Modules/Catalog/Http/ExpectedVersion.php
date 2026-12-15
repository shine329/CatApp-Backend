<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http;

use App\Shared\Http\Concurrency\StaleVersionException;
use App\Shared\Http\Concurrency\VersionCheck;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Optional `If-Unmodified-Since-Version` for catalogue and content writes.
 *
 * The controller reads the header (400 when malformed, as VersionCheck); the
 * Action compares it with the row it has locked, so two concurrent saves can
 * never both pass the check.
 */
final class ExpectedVersion
{
    public static function from(Request $request): ?int
    {
        $header = $request->headers->get(VersionCheck::HEADER);
        if ($header === null || $header === '') {
            return null;
        }
        if (preg_match('/^\d{1,9}$/', $header) !== 1) {
            throw new HttpException(400, 'If-Unmodified-Since-Version must be a whole number.');
        }

        return (int) $header;
    }

    /** Call with the locked row's current version. */
    public static function assert(?int $expected, int $current): void
    {
        if ($expected !== null && $expected !== $current) {
            throw new StaleVersionException($current);
        }
    }
}
