<?php

declare(strict_types=1);

namespace App\Modules\Partners\Domain;

enum DocumentStatus: string
{
    case Submitted = 'submitted';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
}
