<?php

declare(strict_types=1);

namespace App\Modules\Events\Support;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;

/**
 * Error bodies with Laravel's shape `{message, errors?}` (spec § 1.2). The
 * console mock sends fixed headline messages ("Please correct the highlighted
 * fields.") that differ from the first field message, so those are built
 * directly; `/app` validation uses the first error as the message, like the
 * mobile mock.
 */
final class Errors
{
    public const INVALID = 'Please correct the highlighted fields.';

    /** @param array<string, list<string>>|null $errors */
    public static function make(int $status, string $message, ?array $errors = null): HttpResponseException
    {
        $body = ['message' => $message];
        if ($errors !== null && $errors !== []) {
            $body['errors'] = $errors;
        }

        return new HttpResponseException(new JsonResponse($body, $status));
    }

    /** @param array<string, list<string>> $errors */
    public static function invalid(array $errors, string $message = self::INVALID): HttpResponseException
    {
        return self::make(422, $message, $errors);
    }

    /** @param array<string, list<string>>|null $errors */
    public static function conflict(string $message, ?array $errors = null): HttpResponseException
    {
        return self::make(409, $message, $errors);
    }

    /**
     * App validation: `message` is the first error (mobile mock).
     *
     * @param  non-empty-array<string, string>  $errors  key => message
     */
    public static function app(array $errors): HttpResponseException
    {
        $out = [];
        foreach ($errors as $k => $m) {
            $out[$k] = [$m];
        }

        return self::make(422, (string) reset($errors), $out);
    }
}
