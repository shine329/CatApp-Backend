<?php

declare(strict_types=1);

namespace App\Modules\Identity\Support;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;

/**
 * Throws an API error with Laravel's body `{ message, errors? }` and any
 * status: for business-rule failures that carry field errors with a status
 * other than 422 (e.g. `409 "A partner with this email already exists."`,
 * `errors.email ["Duplicate"]`), or a 422 whose headline is not the first
 * field message (`"Please correct the highlighted fields."`).
 */
final class HttpError
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public static function throw(int $status, string $message, array $errors = []): never
    {
        $body = ['message' => $message];
        if ($errors !== []) {
            $body['errors'] = $errors;
        }

        throw new HttpResponseException(new JsonResponse($body, $status));
    }
}
