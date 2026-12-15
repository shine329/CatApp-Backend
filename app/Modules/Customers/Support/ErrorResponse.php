<?php

declare(strict_types=1);

namespace App\Modules\Customers\Support;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;

/**
 * Error bodies with a fixed message plus field errors, as the console mock
 * sends them (`ApiError(status, message, errors)`). Laravel's
 * ValidationException derives its message from the first error, so these are
 * built directly.
 */
final class ErrorResponse
{
    public const INVALID = 'Please correct the highlighted fields.';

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

    /** @param array<string, list<string>>|null $errors */
    private static function make(int $status, string $message, ?array $errors): HttpResponseException
    {
        $body = ['message' => $message];
        if ($errors !== null && $errors !== []) {
            $body['errors'] = $errors;
        }

        return new HttpResponseException(new JsonResponse($body, $status));
    }
}
