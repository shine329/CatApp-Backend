<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

/** App profile languages (M1 spec § 10). */
final class AppLanguage
{
    public const DEFAULT = 'en';

    public const ALL = ['en', 'ml', 'hi'];
}
