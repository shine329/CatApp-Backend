<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

/** Customer CRM status (M1 spec § 10). `merged` is reached only through a merge. */
enum CustomerStatus: string
{
    case Lead = 'lead';
    case Active = 'active';
    case Inactive = 'inactive';
    case Merged = 'merged';

    /** @return list<string> statuses staff may set directly */
    public static function editable(): array
    {
        return [self::Lead->value, self::Active->value, self::Inactive->value];
    }
}
