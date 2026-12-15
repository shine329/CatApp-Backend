<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\Permissions;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Support\HttpError;
use Illuminate\Support\Facades\DB;

/**
 * `PUT /admin/roles/{key}` `{ name, description, permissions[], workspace }`
 * (mock `saveRole`, spec § 7.3). Roles are edited, never created or deleted,
 * in M1. Changes reach users on their next request.
 */
final class SaveRole
{
    /** @param array<string, mixed> $input */
    public function __invoke(Role $role, array $input): Role
    {
        $workspace = $input['workspace'] ?? null;
        if ($workspace !== null && $workspace !== '' && $workspace !== $role->workspace->value) {
            HttpError::throw(422, 'A role’s workspace cannot be changed.', ['workspace' => ['Read-only']]);
        }

        $permissions = InviteUser::stringList($input['permissions'] ?? null, 'permissions');
        $unknown = array_values(array_filter($permissions, fn (string $p): bool => ! Permissions::exists($p)));
        if ($unknown !== []) {
            HttpError::throw(422, 'Unknown permission.', ['permissions' => $unknown]);
        }
        if ($role->key === 'super_admin' && ! in_array('users.manage', $permissions, true)) {
            HttpError::throw(409, 'Super Admin must keep “Manage users, roles and permissions”.');
        }
        if ($role->workspace === Workspace::Partner && array_diff($permissions, [Permissions::PARTNER_PORTAL]) !== []) {
            HttpError::throw(422, 'Partner-workspace roles cannot hold internal permissions.', ['permissions' => ['Internal permission']]);
        }
        if ($role->workspace === Workspace::Internal && in_array(Permissions::PARTNER_PORTAL, $permissions, true)) {
            HttpError::throw(422, 'Internal roles cannot use the partner workspace permission.', ['permissions' => ['partner.portal']]);
        }
        // Belt and braces: the shared bundle rule the seeder also applies.
        $problems = Permissions::validateRoleBundle($role->workspace, $permissions);
        if ($problems !== []) {
            HttpError::throw(422, 'Unknown permission.', ['permissions' => $problems]);
        }
        sort($permissions);

        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $description = is_string($input['description'] ?? null) ? trim($input['description']) : '';
        if (mb_strlen($name) > 120) {
            HttpError::throw(422, 'Use at most 120 characters.', ['name' => ['Too long']]);
        }
        if (mb_strlen($description) > 500) {
            HttpError::throw(422, 'Use at most 500 characters.', ['description' => ['Too long']]);
        }

        return DB::transaction(function () use ($role, $permissions, $name, $description): Role {
            /** @var Role $role */
            $role = Role::query()->whereKey($role->id)->lockForUpdate()->firstOrFail();
            $before = $role->permissionKeys();

            $role->syncPermissions($permissions);
            if ($name !== '') {
                $role->name = $name;
            }
            if ($description !== '') {
                $role->description = $description;
            }
            $role->isDirty() ? $role->save() : $role->touch();

            Audit::record('role.permissions_changed', $role, before: ['permissions' => $before], after: ['permissions' => $permissions], entityLabel: $role->name);

            return $role;
        });
    }
}
