<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Models\MfaChallenge;
use App\Modules\Identity\Support\Totp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Step 2 of a console sign-in: `{ challengeId, code }`.
 *   unknown challenge → 404; expired or used → 410; 5 wrong codes → 429;
 *   wrong code → 422 on `code`.
 */
final class VerifyConsoleMfa
{
    public function __construct(
        private readonly CompleteConsoleLogin $complete,
        private readonly Totp $totp,
    ) {}

    public function __invoke(string $challengeId, string $code): void
    {
        $challenge = MfaChallenge::query()->with('user')->find($challengeId);
        if ($challenge === null) {
            throw new HttpException(404, 'Not found.');
        }

        if ($challenge->consumed_at !== null || $challenge->expires_at->isPast()) {
            throw new HttpException(410, 'This sign-in attempt has expired. Sign in again.');
        }

        if ($challenge->attempts >= MfaChallenge::MAX_ATTEMPTS) {
            throw new HttpException(429, 'Too many incorrect codes. Sign in again.');
        }

        $user = $challenge->user;
        AttemptConsoleLogin::assertCanSignIn($user);

        $step = $user->mfa_secret !== null ? $this->totp->verify($user->mfa_secret, $code, $user->mfa_last_timestep) : null;
        if ($step === null) {
            $challenge->increment('attempts');
            throw ValidationException::withMessages(['code' => ['The code is not correct.']]);
        }

        DB::transaction(function () use ($challenge, $user, $step): void {
            $challenge->forceFill(['consumed_at' => Carbon::now()])->save();
            $user->forceFill([
                'mfa_last_timestep' => $step,
                'mfa_confirmed_at' => $user->mfa_confirmed_at ?? Carbon::now(),
            ])->saveQuietly();

            if ($challenge->enrollment) {
                Audit::record('auth.mfa_enrolled', $user, actor: $user, entityLabel: $user->email);
            }
        });

        ($this->complete)($user, viaMfa: true);
    }
}
