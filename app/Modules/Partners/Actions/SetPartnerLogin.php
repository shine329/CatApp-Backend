<?php

declare(strict_types=1);

namespace App\Modules\Partners\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserInvitation;
use App\Modules\Identity\Support\ConsoleSessions;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Identity\Support\UserAdminRules;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * `PUT /admin/partners/{id}/login` `{ email, password }` (partners.manage).
 *
 * Lets staff give a partner a portal login without the invitation email
 * (asked for by the owner on 20 Dec 2026, while emails can only reach the
 * Resend account owner). Creates the partner's login when it has none, else
 * changes the email and password of its first login. An invited login becomes
 * active (its open invitation is dropped); a suspended one stays suspended.
 * Changing the password ends the login's open sessions. The partner can sign
 * in only while its account is active (see AttemptConsoleLogin).
 */
final class SetPartnerLogin
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function __invoke(User $actor, ServicePartner $partner, array $input): User
    {
        $email = is_string($input['email'] ?? null) ? mb_strtolower(trim($input['email'])) : '';
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 190) {
            HttpError::throw(422, 'Enter a valid email address.', ['email' => ['Invalid']]);
        }
        $password = UserAdminRules::password($input['password'] ?? null);

        $user = self::loginOf($partner);
        if (User::query()->where('email', $email)->when($user !== null, fn ($q) => $q->whereKeyNot($user?->id))->exists()) {
            HttpError::throw(409, 'A user with this email already exists.', ['email' => ['Duplicate']]);
        }

        try {
            return DB::transaction(function () use ($actor, $partner, $user, $email, $password): User {
                if ($user === null) {
                    $user = User::query()->create([
                        'name' => $partner->contact_name !== '' ? $partner->contact_name : $partner->business_name,
                        'email' => $email,
                        'password' => $password,
                        'status' => UserStatus::Active,
                        'workspace' => Workspace::Partner,
                        'partner_id' => $partner->id,
                        'avatar_color' => $partner->logo_color,
                        'invited_by' => $actor->id,
                    ]);
                    $user->syncRoleKeys(['service_partner']);
                    Audit::record('partner.login_created', $partner, after: ['email' => $email, 'passwordSetBy' => 'admin'], entityLabel: $partner->business_name);

                    return $user->refresh();
                }

                $before = ['email' => $user->email, 'status' => $user->status->value];
                $user->email = $email;
                $user->password = $password;
                if ($user->status === UserStatus::Invited) {
                    $user->status = UserStatus::Active;
                    UserInvitation::query()->where('user_id', $user->id)->delete();
                }
                $user->save();
                ConsoleSessions::revoke([$user->id]);

                Audit::record('partner.login_updated', $partner, before: $before,
                    after: ['email' => $email, 'status' => $user->status->value, 'passwordSetBy' => 'admin'], entityLabel: $partner->business_name);

                return $user->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            HttpError::throw(409, 'A user with this email already exists.', ['email' => ['Duplicate']]);
        }
    }

    /** The partner's first portal login, if any. */
    public static function loginOf(ServicePartner $partner): ?User
    {
        return User::query()->where('partner_id', $partner->id)->orderBy('created_at')->orderBy('id')->first();
    }

    /** @return array{email: string, status: string, lastActiveAt: string|null}|null */
    public static function view(?User $user): ?array
    {
        return $user === null ? null : [
            'email' => $user->email,
            'status' => $user->status->value,
            'lastActiveAt' => $user->last_active_at?->toIso8601String(),
        ];
    }
}
