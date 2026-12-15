<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Identity\Support\Invitations;
use App\Modules\Identity\Support\UserAdminRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /public/auth/invitations/{token}/accept` `{ password, name? }`
 * (spec § 7.3). The user becomes `active`; staff enrol MFA on their first
 * sign-in (M0). A partner user still cannot sign in until the partner is approved.
 */
final class AcceptInvitation
{
    public function __invoke(string $token, mixed $password, mixed $name): void
    {
        if (Invitations::findUsable($token) === null) {
            HttpError::throw(410, 'This invitation has expired.');
        }
        $password = UserAdminRules::password($password);
        $name = is_string($name) && trim($name) !== '' ? InviteUser::name($name) : null;

        DB::transaction(function () use ($token, $password, $name): void {
            // Re-read under a lock so two concurrent accepts cannot both win.
            $invitation = Invitations::findUsable($token, lock: true);
            if ($invitation === null) {
                HttpError::throw(410, 'This invitation has expired.');
            }

            /** @var User $user */
            $user = User::query()->whereKey($invitation->user_id)->lockForUpdate()->firstOrFail();
            $user->password = $password;
            if ($name !== null) {
                $user->name = $name;
            }
            $user->status = UserStatus::Active;
            $user->save();

            $invitation->forceFill(['accepted_at' => Carbon::now()])->save();

            Audit::record('user.invitation_accepted', $user, actor: $user, entityLabel: $user->name);
        });
    }
}
