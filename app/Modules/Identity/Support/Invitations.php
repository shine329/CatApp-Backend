<?php

declare(strict_types=1);

namespace App\Modules\Identity\Support;

use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserInvitation;
use Illuminate\Support\Carbon;

/** Issues and resolves invitation tokens (M1 spec § 7.1). */
final class Invitations
{
    /**
     * Issues a new invitation for the user, replacing any earlier one, and
     * returns the raw token (only for the email link). Call inside a transaction.
     */
    public static function issue(User $user, ?User $invitedBy): string
    {
        $token = SecretTokens::generate();
        /** @var int $hours */
        $hours = config('console.invitation_ttl_hours', 72);

        UserInvitation::query()->where('user_id', $user->id)->delete();
        UserInvitation::query()->create([
            'user_id' => $user->id,
            'token_hash' => SecretTokens::hash($token),
            'expires_at' => Carbon::now()->addHours($hours),
            'invited_by_id' => $invitedBy?->id,
            'created_at' => Carbon::now(),
        ]);

        return $token;
    }

    /**
     * The open invitation for a raw token, or null when the token is unknown,
     * expired, already accepted, or its user is no longer waiting to accept.
     */
    public static function findUsable(string $token, bool $lock = false): ?UserInvitation
    {
        if (! SecretTokens::looksValid($token)) {
            return null;
        }

        $query = UserInvitation::query()->where('token_hash', SecretTokens::hash($token));
        if ($lock) {
            $query->lockForUpdate();
        }
        $invitation = $query->first();
        if ($invitation === null || ! $invitation->isUsable()) {
            return null;
        }

        $user = User::query()->find($invitation->user_id);
        if ($user === null || $user->status !== UserStatus::Invited) {
            return null;
        }
        $invitation->setRelation('user', $user);

        return $invitation;
    }

    public static function link(string $token): string
    {
        return config('console.url').'/invite/'.$token;
    }
}
