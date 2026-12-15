<?php

declare(strict_types=1);

namespace App\Modules\Partners\Domain;

enum AvailabilityKind: string
{
    case Blocked = 'blocked';
    case Partial = 'partial';
    case Capacity = 'capacity';
}
