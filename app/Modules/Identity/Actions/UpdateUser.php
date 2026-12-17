<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\Permissions;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Identity\Support\UserAdminRules;
use Illuminate\Support\Facades\DB;

/**
 * `PATCH /admin/users/{id}` `{ roles?, extraPermissions?, title?, name? }`
 * (mock `updateUser`, spec § 7.3). Permission changes take effect on the
 * user's next request: effective permissions are resolved per request.
 */
final class UpdateUser
{
    /** @param array<string, mixed> $input */
    public function __invoke(User $actor, User $user, array $input): User
    {
        $currentRoles = UserAdminRules::roleKeys($user);
        $currentExtra = $user->extraPermissions();
        $actorIsSuper = UserAdminRules::isSuperAdmin($actor);

        $roles = array_key_exists('roles', $input) ? InviteUser::stringList($input['roles'], 'roles') : null;
        $extra = array_key_exists('extraPermissions', $input) ? InviteUser::stringList($input['extraPermissions'], 'extraPermissions') : null;
        $name = array_key_exists('name', $input) ? InviteUser::name($input['name']) : null;
        $title = $user->title;
        if (array_key_exists('title', $input)) {
            $t = $input['title'];
            if ($t !== null && (! is_string($t) || mb_strlen(trim($t)) > 120)) {
                HttpError::throw(422, 'Use at most 120 characters.', ['title' => ['Too long']]);
            }
            $title = is_string($t) && trim($t) !== '' ? trim($t) : null;
        }

        $phone = $user->phone;
        if (array_key_exists('phone', $input)) {
            $phone = InviteUser::phone($input['phone']);
        }

        if ($roles !== null) {
            sort($roles);
            if ($roles === []) {
                HttpError::throw(422, 'Choose at least one role.', ['roles' => ['Required']]);
            }
            if ($user->isPartnerUser() && $roles !== ['service_partner']) {
                HttpError::throw(422, 'Partner accounts can only hold the Service Partner role.', ['roles' => ['Invalid']]);
            }
            $known = Role::query()->whereIn('key', $roles)->get();
            $unknown = array_values(array_diff($roles, $known->pluck('key')->all()));
            if ($unknown !== []) {
                HttpError::throw(422, 'Unknown role.', ['roles' => $unknown]);
            }
            if (! $user->isPartnerUser() && $known->contains(fn (Role $r): bool => $r->workspace === Workspace::Partner)) {
                HttpError::throw(422, 'Partner users are created through partner onboarding.', ['roles' => ['Partner role']]);
            }

            $hadSuper = in_array(UserAdminRules::SUPER_ADMIN, $currentRoles, true);
            $keepsSuper = in_array(UserAdminRules::SUPER_ADMIN, $roles, true);
            if ($user->id === $actor->id && $hadSuper && ! $keepsSuper) {
                HttpError::throw(409, 'You cannot remove your own Super Admin role.');
            }
            if ($keepsSuper && ! $actorIsSuper) {
                HttpError::throw(403, 'Only a super admin can grant Super Admin.');
            }
            if ($hadSuper && ! $keepsSuper && ! $actorIsSuper) {
                HttpError::throw(403, 'Only a super admin can change a Super Admin’s account.');
            }
            if ($hadSuper && ! $keepsSuper && UserAdminRules::otherActiveSuperAdmins($user->id) === 0) {
                HttpError::throw(409, 'There must be at least one active Super Admin.');
            }
        }

        if ($extra !== null) {
            sort($extra);
            $problems = Permissions::validateRoleBundle($user->workspace, $extra);
            if ($problems !== []) {
                HttpError::throw(422, 'These extra permissions cannot be granted.', ['extraPermissions' => $problems]);
            }
        }

        UserAdminRules::assertMayManage($actor, $user);

        return DB::transaction(function () use ($user, $roles, $extra, $name, $title, $phone, $currentRoles, $currentExtra): User {
            $before = [];
            $after = [];

            if ($roles !== null && $roles !== $currentRoles) {
                $user->syncRoleKeys($roles);
                $before['roles'] = $currentRoles;
                $after['roles'] = $roles;
            }
            if ($extra !== null && $extra !== $currentExtra) {
                $user->syncExtraPermissions($extra);
                $before['extraPermissions'] = $currentExtra;
                $after['extraPermissions'] = $extra;
            }
            if ($name !== null && $name !== $user->name) {
                $before['name'] = $user->name;
                $after['name'] = $name;
                $user->name = $name;
            }
            if ($title !== $user->title) {
                $before['title'] = $user->title;
                $after['title'] = $title;
                $user->title = $title;
            }

            if ($phone !== $user->phone) {
                $before['phone'] = $user->phone;
                $after['phone'] = $phone;
                $user->phone = $phone;
            }

            if ($after === []) {
                return $user;
            }

            // Roles live in other tables; the user row still gets a new version.
            $user->isDirty() ? $user->save() : $user->touch();

            Audit::record('user.permissions_changed', $user, before: [
                'roles' => $currentRoles,
                'extraPermissions' => $currentExtra,
                ...array_diff_key($before, ['roles' => 1, 'extraPermissions' => 1]),
            ], after: [
                'roles' => $after['roles'] ?? $currentRoles,
                'extraPermissions' => $after['extraPermissions'] ?? $currentExtra,
                ...array_diff_key($after, ['roles' => 1, 'extraPermissions' => 1]),
            ], entityLabel: $user->name);

            return $user;
        });
    }
}
