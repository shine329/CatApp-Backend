<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Admin;

use App\Modules\Identity\Domain\Permissions;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Console `UserRow` = `User` + `permissionsCount` (spec § 7.2), built for a
 * whole page with four queries instead of several per user.
 */
final class UserRows
{
    /**
     * @param  list<User>  $users
     * @return list<array<string, mixed>>
     */
    public static function build(array $users): array
    {
        $ids = array_map(fn (User $u): string => $u->id, $users);
        if ($ids === []) {
            return [];
        }

        /** @var array<string, list<string>> $roles user id => role keys */
        $roles = [];
        /** @var array<string, list<string>> $rolePerms user id => permissions via roles */
        $rolePerms = [];
        $rows = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->whereIn('user_roles.user_id', $ids)
            ->orderBy('roles.key')
            ->get(['user_roles.user_id', 'roles.key', 'roles.id']);
        $roleIds = [];
        foreach ($rows as $row) {
            $roles[(string) $row->user_id][] = (string) $row->key;
            $roleIds[(string) $row->user_id][] = (string) $row->id;
        }
        $permsByRole = [];
        foreach (DB::table('role_permissions')->whereIn('role_id', array_unique(array_merge([], ...array_values($roleIds))))->get() as $row) {
            $permsByRole[(string) $row->role_id][] = (string) $row->permission;
        }
        foreach ($roleIds as $userId => $list) {
            foreach ($list as $roleId) {
                foreach ($permsByRole[$roleId] ?? [] as $p) {
                    $rolePerms[$userId][] = $p;
                }
            }
        }

        /** @var array<string, list<string>> $extra */
        $extra = [];
        foreach (DB::table('user_extra_permissions')->whereIn('user_id', $ids)->orderBy('permission')->get() as $row) {
            $extra[(string) $row->user_id][] = (string) $row->permission;
        }

        // Events each user is the assigned executive of (any state), for the Executives page.
        /** @var array<string, int> $assigned */
        $assigned = [];
        foreach (DB::table('events')->whereIn('assigned_executive_id', $ids)->groupBy('assigned_executive_id')
            ->selectRaw('assigned_executive_id, count(*) as n')->get() as $row) {
            $assigned[(string) $row->assigned_executive_id] = (int) $row->n;
        }

        $out = [];
        foreach ($users as $u) {
            $effective = array_intersect(Permissions::keys(), array_unique([...($rolePerms[$u->id] ?? []), ...($extra[$u->id] ?? [])]));

            $out[] = array_filter([
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'phone' => $u->phone,
                'title' => $u->title,
                'roles' => $roles[$u->id] ?? [],
                'extraPermissions' => $extra[$u->id] ?? [],
                'status' => $u->status->value,
                'workspace' => $u->workspace->value,
                'partnerId' => $u->partner_id,
                'avatarColor' => $u->avatar_color,
                'mfaEnabled' => $u->mfaEnabled(),
                'version' => $u->version,
                'createdAt' => $u->created_at?->toIso8601ZuluString(),
                'lastActiveAt' => $u->last_active_at?->toIso8601ZuluString(),
                'permissionsCount' => count($effective),
                'assignedEventCount' => $assigned[$u->id] ?? 0,
            ], fn ($v) => $v !== null);
        }

        return $out;
    }
}
