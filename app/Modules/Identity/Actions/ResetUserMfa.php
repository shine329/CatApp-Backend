<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Models\MfaChallenge;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\ConsoleSessions;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Identity\Support\UserAdminRules;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/users/{id}/mfa-reset` `{ reason }` (spec § 7.3, design § 15):
 * clears the TOTP enrolment (the user enrols again on the next sign-in),
 * drops pending MFA challenges and ends the user's sessions.
 */
final class ResetUserMfa
{
    public function __invoke(User $actor, User $user, mixed $reason): void
    {
        if ($user->id === $actor->id) {
            HttpError::throw(409, 'Use your own security settings to change MFA.');
        }
        $reason = UserAdminRules::reason($reason);
        UserAdminRules::assertMayManage($actor, $user);

        DB::transaction(function () use ($user, $reason): void {
            $wasEnabled = $user->mfaEnabled();
            $user->forceFill(['mfa_secret' => null, 'mfa_confirmed_at' => null, 'mfa_last_timestep' => null])->save();
            MfaChallenge::query()->where('user_id', $user->id)->whereNull('consumed_at')->delete();
            ConsoleSessions::revoke([$user->id]);

            Audit::record('user.mfa_reset', $user, before: ['mfaEnabled' => $wasEnabled], after: ['mfaEnabled' => false], reason: $reason, entityLabel: $user->name);
        });
    }
}
