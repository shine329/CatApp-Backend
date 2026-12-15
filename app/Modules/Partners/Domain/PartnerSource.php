<?php

declare(strict_types=1);

namespace App\Modules\Partners\Domain;

enum PartnerSource: string
{
    case SelfRegistration = 'self_registration';
    case AdminCreated = 'admin_created';
}
