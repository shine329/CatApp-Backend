<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\ConsoleSessions;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Identity\Support\UserAdminRules;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/users/{id}/status` `{ status: active|suspended, reason }`
 * (mock `setUserStatus`, spec § 7.3). Suspending ends the user's sessions at once.
 */
final class SetUserStatus
{
    public function __invoke(User $actor, User $user, mixed $status, mixed $reason): User
    {
        $target = is_string($status) ? UserStatus::tryFrom($status) : null;
        if ($target === null || $target === UserStatus::Invited) {
            HttpError::throw(422, 'Choose active or suspended.', ['status' => ['Invalid']]);
        }
        if ($user->id === $actor->id) {
            HttpError::throw(409, 'You cannot suspend yourself.');
        }
        $reason = UserAdminRules::reason($reason);
        UserAdminRules::assertMayManage($actor, $user);

        if ($target === UserStatus::Active && $user->status === UserStatus::Invited) {
            HttpError::throw(409, 'This user has not accepted the invitation yet.');
        }
        if ($target === UserStatus::Suspended && UserAdminRules::isSuperAdmin($user)
            && $user->status === UserStatus::Active && UserAdminRules::otherActiveSuperAdmins($user->id) === 0) {
            HttpError::throw(409, 'There must be at least one active Super Admin.');
        }
        if ($user->status === $target) {
            return $user;
        }

        return DB::transaction(function () use ($user, $target, $reason): User {
            $before = $user->status;
            $user->status = $target;
            $user->save();

            if ($target === UserStatus::Suspended) {
                ConsoleSessions::revoke([$user->id]);
            }

            Audit::record(
                $target === UserStatus::Suspended ? 'user.suspended' : 'user.reactivated',
                $user,
                before: ['status' => $before->value],
                after: ['status' => $target->value],
                reason: $reason,
                entityLabel: $user->name,
            );

            return $user->refresh();
        });
    }
}
