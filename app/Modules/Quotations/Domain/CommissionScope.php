<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Domain;

/** `commission_rules.scope` (M2 spec § 1.2). */
enum CommissionScope: string
{
    case Default = 'default';
    case ServiceCategory = 'service_category';
    case Partner = 'partner';
}
