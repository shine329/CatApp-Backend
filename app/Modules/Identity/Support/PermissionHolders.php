<?php

declare(strict_types=1);

namespace App\Modules\Identity\Support;

use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who holds a permission (effective permissions: roles plus extra
 * permissions), e.g. notification recipients (mock `usersWith`).
 */
final class PermissionHolders
{
    /**
     * Ids of active internal users holding any of the permissions.
     *
     * @return list<string>
     */
    public static function activeInternalUserIds(string ...$permissions): array
    {
        /** @var list<string> $ids */
        $ids = DB::table('users')
            ->where('status', UserStatus::Active->value)
            ->where('workspace', Workspace::Internal->value)
            ->where(function (Builder $q) use ($permissions): void {
                $q->whereExists(fn (Builder $s) => $s->selectRaw('1')
                    ->from('user_roles')
                    ->join('role_permissions', 'role_permissions.role_id', '=', 'user_roles.role_id')
                    ->whereColumn('user_roles.user_id', 'users.id')
                    ->whereIn('role_permissions.permission', $permissions))
                    ->orWhereExists(fn (Builder $s) => $s->selectRaw('1')
                        ->from('user_extra_permissions')
                        ->whereColumn('user_extra_permissions.user_id', 'users.id')
                        ->whereIn('user_extra_permissions.permission', $permissions));
            })
            ->orderBy('id')
            ->pluck('id')
            ->all();

        return $ids;
    }
}
