<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Mail\PasswordResetMail;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Identity\Support\PasswordResets;
use App\Modules\Identity\Support\UserAdminRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Password-reset emails: admin-triggered (`POST /admin/users/{id}/password-reset`,
 * mock `sendPasswordReset`) and self-service (`POST /public/auth/password/forgot`).
 */
final class SendPasswordReset
{
    /** Admin-triggered. Returns the raw token (exposed only in `local`). */
    public function __invoke(User $actor, User $user): string
    {
        UserAdminRules::assertMayManage($actor, $user);
        if ($user->status === UserStatus::Invited) {
            HttpError::throw(409, 'This user has not accepted the invitation yet.');
        }

        $token = DB::transaction(function () use ($user): string {
            $token = PasswordResets::issue($user);
            Audit::record('user.password_reset_sent', $user, entityLabel: $user->name);

            return $token;
        });
        self::sendEmail($user, $token);

        return $token;
    }

    /**
     * Forgot password. Never reveals whether the email exists: the caller
     * always answers 200; only an active user gets a token and an email.
     */
    public function forgot(mixed $email): void
    {
        if (! is_string($email) || trim($email) === '' || strlen($email) > 255) {
            return;
        }

        $user = User::query()->where('email', mb_strtolower(trim($email)))->first();
        if ($user === null || $user->status !== UserStatus::Active) {
            return;
        }

        $token = DB::transaction(function () use ($user): string {
            $token = PasswordResets::issue($user);
            Audit::record('user.password_reset_sent', $user, reason: 'Requested from the sign-in page', actor: null, entityLabel: $user->name);

            return $token;
        });
        self::sendEmail($user, $token);
    }

    private static function sendEmail(User $user, string $token): void
    {
        try {
            Mail::to($user->email)->send(new PasswordResetMail($user->name, PasswordResets::link($token)));
        } catch (Throwable $e) {
            // Never let a mail failure reveal anything or undo the token.
            Log::error('Password reset email failed', ['user_id' => $user->id, 'exception' => $e->getMessage()]);
            report($e);
        }
    }
}
