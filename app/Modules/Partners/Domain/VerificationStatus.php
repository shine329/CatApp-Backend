<?php

declare(strict_types=1);

namespace App\Modules\Partners\Domain;

enum VerificationStatus: string
{
    case Applied = 'applied';
    case UnderReview = 'under_review';
    case InfoRequested = 'info_requested';
    case Verified = 'verified';
    case Rejected = 'rejected';
}
