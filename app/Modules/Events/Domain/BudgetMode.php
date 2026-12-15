<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

enum BudgetMode: string
{
    case Amount = 'amount';
    case Range = 'range';
    case Undecided = 'undecided';
}
