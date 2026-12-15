<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Identity\Domain\Permissions;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\Role;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * The six default roles from the console's DEFAULT_ROLES. Idempotent: existing
 * roles keep runtime edits to their permissions; missing roles are created.
 */
final class RolesSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Permissions::defaultRoles() as $def) {
            $workspace = Workspace::from($def['workspace']);
            $problems = Permissions::validateRoleBundle($workspace, $def['permissions']);
            if ($problems !== []) {
                throw new RuntimeException("Role {$def['key']}: ".implode('; ', $problems));
            }

            $role = Role::query()->where('key', $def['key'])->first();
            if ($role !== null) {
                continue;
            }

            $role = Role::query()->create([
                'key' => $def['key'],
                'name' => $def['name'],
                'description' => $def['description'],
                'workspace' => $workspace,
                'system' => $def['system'],
            ]);
            $role->syncPermissions($def['permissions']);
        }
    }
}
