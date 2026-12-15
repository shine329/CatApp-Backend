<?php

declare(strict_types=1);

namespace App\Modules\Partners\Domain;

enum CommissionModel: string
{
    case Percentage = 'percentage';
    case FixedFee = 'fixed_fee';
}
