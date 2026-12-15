<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\ConsoleSessions;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Identity\Support\PasswordResets;
use App\Modules\Identity\Support\UserAdminRules;
use Illuminate\Support\Facades\DB;

/**
 * `POST /public/auth/password/reset` `{ token, password }` (spec § 7.3):
 * unknown/expired token → 410; short password → 422. Sets the password,
 * deletes the token and revokes every console session of the user.
 */
final class ResetPassword
{
    public function __invoke(mixed $token, mixed $password): void
    {
        $user = is_string($token) ? PasswordResets::findUser($token) : null;
        if ($user === null || $user->status === UserStatus::Invited) {
            HttpError::throw(410, 'This reset link has expired. Request a new one.');
        }
        $password = UserAdminRules::password($password);

        DB::transaction(function () use ($user, $password): void {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $locked->password = $password;
            $locked->save();

            PasswordResets::forget($locked);
            ConsoleSessions::revoke([$locked->id]);

            Audit::record('user.password_reset', $locked, actor: $locked, entityLabel: $locked->name);
        });
    }
}
