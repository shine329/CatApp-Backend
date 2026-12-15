<?php

declare(strict_types=1);

namespace App\Shared\Http\Concurrency;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class StaleVersionException extends HttpException
{
    public function __construct(public readonly int $currentVersion)
    {
        parent::__construct(409, 'This record was changed by someone else. Reload it and try again.');
    }

    public function render(): JsonResponse
    {
        return new JsonResponse([
            'message' => $this->getMessage(),
            'currentVersion' => $this->currentVersion,
        ], 409);
    }
}
