<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\AvatarPalette;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Identity\Support\UserAdminRules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/users` `{ name, email, roles[], extraPermissions?, title?, password }`.
 *
 * Adds an internal staff user who is active at once, with a starting password
 * the admin chose (asked for by the owner on 16 Dec 2026, while invitation
 * emails can only reach the Resend account owner). Same checks as an
 * invitation; no email is sent. Staff MFA still applies at their sign-in.
 */
final class CreateUserWithPassword
{
    /** @param  array<string, mixed>  $input */
    public function __invoke(User $actor, array $input): User
    {
        $v = InviteUser::validatedStaff($actor, $input);
        $password = UserAdminRules::password($input['password'] ?? null);

        try {
            return DB::transaction(function () use ($actor, $v, $password): User {
                $user = User::query()->create([
                    'name' => $v['name'],
                    'email' => $v['email'],
                    'password' => $password,
                    'title' => $v['title'],
                    'phone' => $v['phone'],
                    'status' => UserStatus::Active,
                    'workspace' => Workspace::Internal,
                    'avatar_color' => AvatarPalette::pick(User::query()->count()),
                    'invited_by' => $actor->id,
                ]);
                $user->syncRoleKeys($v['roles']);
                if ($v['extraPermissions'] !== []) {
                    $user->syncExtraPermissions($v['extraPermissions']);
                }

                Audit::record('user.created', $user, after: array_filter([
                    'roles' => $v['roles'],
                    'extraPermissions' => $v['extraPermissions'] !== [] ? $v['extraPermissions'] : null,
                    'passwordSetBy' => 'admin',
                ], fn ($x) => $x !== null), entityLabel: $user->name);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            HttpError::throw(409, 'A user with this email already exists.', ['email' => ['Duplicate']]);
        }
    }
}
