<?php

declare(strict_types=1);

namespace App\Modules\Customers\Support;

use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\User;

/** Lookups of staff users for assignment (M1 spec § 4.3: "an active internal user"). */
final class StaffDirectory
{
    public const NOT_ACTIVE_INTERNAL = 'Choose an active internal user.';

    public static function activeInternal(mixed $id): ?User
    {
        if (! is_string($id) || $id === '' || strlen($id) > 26) {
            return null;
        }

        return User::query()
            ->whereKey($id)
            ->where('status', UserStatus::Active->value)
            ->where('workspace', Workspace::Internal->value)
            ->first();
    }

    public static function requireActiveInternal(mixed $id, string $field): User
    {
        return self::activeInternal($id)
            ?? throw ErrorResponse::invalid([$field => [self::NOT_ACTIVE_INTERNAL]], self::NOT_ACTIVE_INTERNAL);
    }
}
