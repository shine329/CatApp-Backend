<?php

declare(strict_types=1);

namespace App\Shared\StateMachine;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A refused status change (console `TransitionError`). Renders itself as
 * `409 {message}` with the console's text:
 * `This {entity} cannot move from "{from}" to "{to}".` (underscores → spaces).
 */
final class TransitionError extends HttpException
{
    public function __construct(
        public readonly string $entity,
        public readonly string $from,
        public readonly string $to,
    ) {
        parent::__construct(409, sprintf(
            'This %s cannot move from "%s" to "%s".',
            $entity,
            str_replace('_', ' ', $from),
            str_replace('_', ' ', $to),
        ));
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => $this->getMessage()], 409);
    }
}
