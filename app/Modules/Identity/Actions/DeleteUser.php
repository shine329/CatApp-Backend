<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\ConsoleSessions;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Identity\Support\UserAdminRules;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * `DELETE /admin/users/{id}` `{ reason }` (users.manage), asked for by the owner
 * on 16 Dec 2026. Removes an internal staff account for good.
 *
 * Refused for: yourself; a Super Admin unless you are one; the last active Super
 * Admin; partner users (managed through their partner); anyone who created or is
 * assigned to an event (reassign the events, or suspend the user instead, so the
 * history keeps its names). Roles, extra permissions, invitations, MFA challenges
 * and saved filters go with the user; customer, note, task and partner links to
 * them are cleared. The audit log keeps a `user.deleted` entry with the reason.
 */
final class DeleteUser
{
    public function __invoke(User $actor, User $user, mixed $reason): void
    {
        if ($user->id === $actor->id) {
            HttpError::throw(409, 'You cannot delete your own account.');
        }
        $reason = UserAdminRules::reason($reason);
        UserAdminRules::assertMayManage($actor, $user);

        if ($user->isPartnerUser()) {
            HttpError::throw(422, 'Partner logins are managed from the partner’s page.');
        }
        if (UserAdminRules::isSuperAdmin($user) && $user->status === UserStatus::Active
            && UserAdminRules::otherActiveSuperAdmins($user->id) === 0) {
            HttpError::throw(409, 'There must be at least one active Super Admin.');
        }

        $events = DB::table('events')
            ->where('created_by_staff_id', $user->id)
            ->orWhere('assigned_executive_id', $user->id)
            ->count();
        if ($events > 0) {
            HttpError::throw(409, "This user created or is assigned to {$events} event(s). Reassign them first, or suspend the user instead.");
        }

        try {
            DB::transaction(function () use ($user, $reason): void {
                Audit::record('user.deleted', $user, before: [
                    'email' => $user->email,
                    'status' => $user->status->value,
                    'roles' => UserAdminRules::roleKeys($user),
                ], reason: $reason, entityLabel: $user->name);

                ConsoleSessions::revoke([$user->id]);
                DB::table('users')->where('invited_by', $user->id)->update(['invited_by' => null]);
                $user->delete();
            });
        } catch (QueryException) {
            // A table added later that still points at this user.
            HttpError::throw(409, 'This user is still linked to other records. Suspend the user instead.');
        }
    }
}
