<?php

declare(strict_types=1);

namespace App\Shared\Http\Concurrency;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Optimistic concurrency (design § 5.2): the client sends the record's integer
 * `version` in `If-Unmodified-Since-Version`; a mismatch is a 409.
 *
 * With $required = true a missing header is a 428 (Precondition Required), for
 * endpoints where a blind overwrite must never happen (drafts, event edits).
 */
final class VersionCheck
{
    public const HEADER = 'If-Unmodified-Since-Version';

    public static function assert(Request $request, Model $model, bool $required = false): void
    {
        $header = $request->headers->get(self::HEADER);

        if ($header === null || $header === '') {
            if ($required) {
                throw new HttpException(428, 'Send the If-Unmodified-Since-Version header with the version you last loaded.');
            }

            return;
        }

        if (preg_match('/^\d+$/', $header) !== 1) {
            throw new HttpException(400, 'If-Unmodified-Since-Version must be a whole number.');
        }

        $current = (int) $model->getAttribute('version');
        if ((int) $header !== $current) {
            throw new StaleVersionException($current);
        }
    }
}
