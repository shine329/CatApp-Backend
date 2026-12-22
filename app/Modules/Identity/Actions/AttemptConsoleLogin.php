<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\MfaChallenge;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\Totp;
use App\Modules\Identity\Support\UserAdminRules;
use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Step 1 of a console sign-in (email + password). Rules from the console mock
 * (`checkLogin`, server/admin.ts):
 *   - the same 401 message for an unknown email and a wrong password;
 *   - suspended → 403; invited (not yet activated) → 403 with the right wording.
 *
 * Staff always need a TOTP code next (design § 15 #9). Partners need one only if
 * they turned MFA on. A staff user who has not enrolled yet gets a new secret to
 * add to an authenticator app; the first valid code confirms it.
 */
final class AttemptConsoleLogin
{
    public function __construct(
        private readonly CompleteConsoleLogin $complete,
        private readonly Totp $totp,
    ) {}

    /**
     * @return array{mfaRequired: bool, challengeId?: string, expiresAt?: string, mfaEnrollment?: array{secret: string, otpauthUri: string}}
     */
    public function __invoke(string $email, string $password, ?string $ip): array
    {
        $user = User::query()->where('email', mb_strtolower(trim($email)))->first();

        // Hash something even for unknown emails so timing does not reveal them.
        $passwordOk = Hash::check($password, $user !== null ? $user->password : self::dummyHash());
        if ($user === null || ! $passwordOk) {
            throw new HttpException(401, 'Email or password is incorrect.');
        }

        self::assertCanSignIn($user);

        if (! $user->mfaRequired()) {
            ($this->complete)($user, viaMfa: false);

            return ['mfaRequired' => false];
        }

        if (self::skipsMfa($user)) {
            Audit::record('auth.mfa_skipped', $user, after: ['reason' => 'MFA_SKIP_SUPER_ADMIN', 'roles' => UserAdminRules::roleKeys($user)], actor: $user, entityLabel: $user->email);
            ($this->complete)($user, viaMfa: false);

            return ['mfaRequired' => false];
        }

        $enrollment = ! $user->mfaEnabled();
        $result = [];
        if ($enrollment) {
            $secret = $this->totp->newSecret();
            $user->forceFill(['mfa_secret' => $secret, 'mfa_confirmed_at' => null, 'mfa_last_timestep' => null])->saveQuietly();
            $result['mfaEnrollment'] = [
                'secret' => $secret,
                'otpauthUri' => $this->totp->provisioningUri((string) config('catapp.mfa.issuer'), $user->email, $secret),
            ];
        }

        $challenge = MfaChallenge::query()->create([
            'user_id' => $user->id,
            'enrollment' => $enrollment,
            'expires_at' => Carbon::now()->addMinutes(MfaChallenge::TTL_MINUTES),
            'ip' => $ip,
        ]);

        return [
            'mfaRequired' => true,
            'challengeId' => $challenge->id,
            'expiresAt' => $challenge->expires_at->toIso8601ZuluString(),
            ...$result,
        ];
    }

    /** Roles that may sign in without a code while the skip is on (owner's request, 16 and 22 Dec 2026). */
    private const MFA_SKIP_ROLES = [UserAdminRules::SUPER_ADMIN, 'customer_care'];

    /**
     * `MFA_SKIP_SUPER_ADMIN=true` (config catapp.mfa.skip_super_admin): an internal
     * Super Admin, or an executive (Customer Care Executive) whose roles are all in
     * MFA_SKIP_ROLES, who has not enrolled TOTP signs in without a code. Anyone who
     * also holds another staff role still needs a code. Once they enrol, the code is
     * required again.
     */
    private static function skipsMfa(User $user): bool
    {
        if (config('catapp.mfa.skip_super_admin') !== true || $user->workspace !== Workspace::Internal || $user->mfaEnabled()) {
            return false;
        }
        $roles = UserAdminRules::roleKeys($user);

        return $roles !== [] && (in_array(UserAdminRules::SUPER_ADMIN, $roles, true) || array_diff($roles, self::MFA_SKIP_ROLES) === []);
    }

    private static ?string $dummyHash = null;

    private static function dummyHash(): string
    {
        return self::$dummyHash ??= Hash::make(bin2hex(random_bytes(16)));
    }

    /**
     * Sign-in checks, in the mock's order (`checkLogin`, spec § 5.6):
     *   1. suspended user → 403;
     *   2. partner user: partner `pending` or user `invited` → 403 "under review";
     *      partner `suspended` (or missing) → 403 "suspended";
     *   3. internal user `invited` → 403 "accept your invitation".
     */
    public static function assertCanSignIn(User $user): void
    {
        $suspendedPartner = 'This partner account is suspended. Contact CatApp partner relations.';

        if ($user->status === UserStatus::Suspended) {
            throw new HttpException(403, $user->isPartnerUser()
                ? $suspendedPartner
                : 'This account is suspended. Contact your administrator.');
        }

        if ($user->isPartnerUser()) {
            $accountStatus = $user->partner_id !== null
                ? ServicePartner::query()->whereKey($user->partner_id)->value('account_status')
                : null;
            $account = $accountStatus instanceof AccountStatus ? $accountStatus : AccountStatus::tryFrom((string) $accountStatus);

            if ($account === AccountStatus::Pending || $user->status === UserStatus::Invited) {
                throw new HttpException(403, 'Your partner application is under review. We will email you when it is approved.');
            }
            if ($account !== AccountStatus::Active) {
                throw new HttpException(403, $suspendedPartner);
            }

            return;
        }

        if ($user->status === UserStatus::Invited) {
            throw new HttpException(403, 'Accept your invitation email to activate this account.');
        }
    }
}
