<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

enum UserStatus: string
{
    case Invited = 'invited';
    case Active = 'active';
    case Suspended = 'suspended';
}
