<?php

declare(strict_types=1);

namespace App\Modules\Partners\Domain;

enum AccountStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Suspended = 'suspended';
}
