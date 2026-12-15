<?php

declare(strict_types=1);

namespace App\Shared\Http\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** 429 with a Retry-After header. */
final class TooManyRequests extends HttpException
{
    public function __construct(string $message, ?int $retryAfterSeconds = null)
    {
        parent::__construct(429, $message, null, $retryAfterSeconds !== null ? ['Retry-After' => (string) max(1, $retryAfterSeconds)] : []);
    }
}
