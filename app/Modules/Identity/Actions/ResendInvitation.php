<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Identity\Support\Invitations;
use App\Modules\Identity\Support\UserAdminRules;
use Illuminate\Support\Facades\DB;

/** `POST /admin/users/{id}/invitations`: a new link replaces the old one (spec § 7.2). */
final class ResendInvitation
{
    public function __invoke(User $actor, User $user): string
    {
        UserAdminRules::assertMayManage($actor, $user);
        if ($user->status !== UserStatus::Invited) {
            HttpError::throw(409, 'This user has already accepted the invitation.');
        }

        $token = DB::transaction(function () use ($actor, $user): string {
            $token = Invitations::issue($user, $actor);
            Audit::record('user.invitation_resent', $user, entityLabel: $user->name);

            return $token;
        });
        InviteUser::sendEmail($user, $token);

        return $token;
    }
}
