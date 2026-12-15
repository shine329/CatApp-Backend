<?php

declare(strict_types=1);

namespace App\Modules\Customers\Http\Admin;

use App\Modules\Identity\Models\User;

/** Console `UserRef` = `{ id, name, avatarColor, title? }`. */
final class UserRef
{
    /** @return array<string, string>|null */
    public static function of(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }

        return array_filter([
            'id' => $user->id,
            'name' => $user->name,
            'avatarColor' => $user->avatar_color,
            'title' => $user->title,
        ], fn (?string $v): bool => $v !== null);
    }
}
