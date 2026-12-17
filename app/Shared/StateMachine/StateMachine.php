<?php

declare(strict_types=1);

namespace App\Shared\StateMachine;

/**
 * Port of the console `canTransition` / `assertTransition` (M2 spec § 2):
 * a move is allowed iff `from ≠ to` and `to` is listed for `from`.
 *
 * Entities used in messages: `quotation request`, `quotation`, `proposal`.
 */
final class StateMachine
{
    public static function can(TransitionalEnum $from, TransitionalEnum $to): bool
    {
        if ($from === $to || $from::class !== $to::class) {
            return false;
        }

        return in_array($to, $from->allowedTransitions(), true);
    }

    /** @throws TransitionError (409) when the move is not allowed */
    public static function assert(string $entity, TransitionalEnum $from, TransitionalEnum $to): void
    {
        if (! self::can($from, $to)) {
            throw new TransitionError($entity, (string) $from->value, (string) $to->value);
        }
    }
}
