<?php

declare(strict_types=1);

namespace App\Modules\Identity\Support;

use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/** Shared checks for the staff user-management Actions (M1 spec § 7.3). */
final class UserAdminRules
{
    public const SUPER_ADMIN = 'super_admin';

    /** @return list<string> */
    public static function roleKeys(User $user): array
    {
        /** @var list<string> $keys */
        $keys = $user->roles()->orderBy('key')->pluck('key')->all();

        return $keys;
    }

    public static function isSuperAdmin(User $user): bool
    {
        return in_array(self::SUPER_ADMIN, self::roleKeys($user), true);
    }

    /**
     * Only a super admin may act on another super admin's account (status,
     * password reset, MFA reset, roles). Without this, any `users.manage`
     * holder could lock every super admin out.
     */
    public static function assertMayManage(User $actor, User $target): void
    {
        if ($actor->id !== $target->id && self::isSuperAdmin($target) && ! self::isSuperAdmin($actor)) {
            HttpError::throw(403, 'Only a super admin can change a Super Admin’s account.');
        }
    }

    /** Active super admins other than the given user. */
    public static function otherActiveSuperAdmins(string $exceptUserId): int
    {
        return DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.key', self::SUPER_ADMIN)
            ->where('users.status', UserStatus::Active->value)
            ->where('users.id', '!=', $exceptUserId)
            ->count();
    }

    public static function reason(mixed $reason): string
    {
        $reason = is_string($reason) ? trim($reason) : '';
        if ($reason === '') {
            HttpError::throw(422, 'A reason is required.', ['reason' => ['Required']]);
        }
        if (mb_strlen($reason) > 1000) {
            HttpError::throw(422, 'Use at most 1000 characters.', ['reason' => ['Too long']]);
        }

        return $reason;
    }

    /** Spec § 7.3: at least 8 characters (bcrypt reads at most 72 bytes). */
    public static function password(mixed $password, string $tooShort = 'Use at least 8 characters.'): string
    {
        if (! is_string($password) || mb_strlen($password) < 8) {
            HttpError::throw(422, $tooShort, ['password' => ['Too short']]);
        }
        if (strlen($password) > 72) {
            HttpError::throw(422, 'Use at most 72 characters.', ['password' => ['Too long']]);
        }

        return $password;
    }
}
