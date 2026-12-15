<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

enum EventSetting: string
{
    case Indoor = 'indoor';
    case Outdoor = 'outdoor';
    case Both = 'both';
    case Undecided = 'undecided';
}
