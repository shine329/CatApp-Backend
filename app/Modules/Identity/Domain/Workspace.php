<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

enum Workspace: string
{
    case Internal = 'internal';
    case Partner = 'partner';

    /** The auth guard a console user of this workspace signs in with. */
    public function guard(): string
    {
        return match ($this) {
            self::Internal => 'staff',
            self::Partner => 'partner',
        };
    }
}
