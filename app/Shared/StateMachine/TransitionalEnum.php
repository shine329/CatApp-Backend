<?php

declare(strict_types=1);

namespace App\Shared\StateMachine;

use BackedEnum;

/**
 * A status enum with an explicit transition table (console `transitions.ts`).
 * `StateMachine::assert()` refuses any move that is not listed.
 */
interface TransitionalEnum extends BackedEnum
{
    /** @return list<static> the statuses this one may move to */
    public function allowedTransitions(): array;
}
