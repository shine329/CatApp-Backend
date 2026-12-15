<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

/** Console `TaskStatus` (spec § 9.2). */
enum TaskStatus: string
{
    case Open = 'open';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Cancelled = 'cancelled';

    /** @return list<string> statuses that keep a task (and its auto key) open */
    public static function openValues(): array
    {
        return [self::Open->value, self::InProgress->value];
    }
}
