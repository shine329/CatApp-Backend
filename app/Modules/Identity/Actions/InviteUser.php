<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\AvatarPalette;
use App\Modules\Identity\Domain\Permissions;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Mail\InvitationMail;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Identity\Support\Invitations;
use App\Modules\Identity\Support\UserAdminRules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * `POST /admin/users/invitations` (mock `inviteUser`, spec § 7.3) and the
 * partner-user invitation sent when staff create a partner with `inviteUser`
 * (decision 11).
 *
 * The user is created `invited` with an unusable random password; the
 * invitation email carries a 72-hour link to `{CONSOLE_URL}/invite/{token}`.
 * Returns the user and the raw token (the controller exposes the token only
 * in the `local` environment).
 */
final class InviteUser
{
    /**
     * @param  array<string, mixed>  $input  { name, email, roles[], extraPermissions?, title? }
     * @return array{user: User, token: string}
     */
    public function __invoke(User $actor, array $input): array
    {
        $v = self::validatedStaff($actor, $input);

        [$user, $token] = $this->create(
            actor: $actor,
            name: $v['name'],
            email: $v['email'],
            workspace: Workspace::Internal,
            roles: $v['roles'],
            extraPermissions: $v['extraPermissions'],
            title: $v['title'],
            partnerId: null,
            avatarColor: null,
            phone: $v['phone'],
        );
        self::sendEmail($user, $token);

        return ['user' => $user, 'token' => $token];
    }

    /**
     * Shared checks for a new internal staff user (invite or direct create):
     * name, email (free), title, roles (internal, known, super admin only by a
     * super admin) and extra permissions.
     *
     * @param  array<string, mixed>  $input
     * @return array{name: string, email: string, title: ?string, phone: ?string, roles: list<string>, extraPermissions: list<string>}
     */
    public static function validatedStaff(User $actor, array $input): array
    {
        $name = self::name($input['name'] ?? null);
        $email = self::email($input['email'] ?? null);

        $title = $input['title'] ?? null;
        if ($title !== null && (! is_string($title) || mb_strlen(trim($title)) > 120)) {
            HttpError::throw(422, 'Use at most 120 characters.', ['title' => ['Too long']]);
        }
        $title = is_string($title) && trim($title) !== '' ? trim($title) : null;
        $phone = self::phone($input['phone'] ?? null);

        $roles = self::stringList($input['roles'] ?? null, 'roles');
        if ($roles === []) {
            HttpError::throw(422, 'Choose at least one role.', ['roles' => ['Required']]);
        }
        $known = Role::query()->whereIn('key', $roles)->get()->keyBy('key');
        $unknown = array_values(array_diff($roles, $known->keys()->all()));
        if ($unknown !== []) {
            HttpError::throw(422, 'Unknown role.', ['roles' => $unknown]);
        }
        if ($known->contains(fn (Role $r): bool => $r->workspace === Workspace::Partner)) {
            HttpError::throw(422, 'Partner users are created through partner onboarding.', ['roles' => ['Partner role']]);
        }
        if (in_array(UserAdminRules::SUPER_ADMIN, $roles, true) && ! UserAdminRules::isSuperAdmin($actor)) {
            HttpError::throw(403, 'Only a super admin can invite another super admin.');
        }

        $extra = self::stringList($input['extraPermissions'] ?? [], 'extraPermissions');
        $problems = Permissions::validateRoleBundle(Workspace::Internal, $extra);
        if ($problems !== []) {
            HttpError::throw(422, 'These extra permissions cannot be granted.', ['extraPermissions' => $problems]);
        }

        self::assertEmailFree($email);

        return ['name' => $name, 'email' => $email, 'title' => $title, 'phone' => $phone, 'roles' => $roles, 'extraPermissions' => $extra];
    }

    /**
     * Decision 11: a login for a staff-created partner (workspace `partner`,
     * role `service_partner`). Call inside the partner-creating transaction;
     * the email is sent after it commits.
     *
     * @return array{user: User, token: string}
     */
    public function partnerUser(User $actor, string $partnerId, string $name, string $email, string $avatarColor): array
    {
        [$user, $token] = $this->create(
            actor: $actor,
            name: $name,
            email: $email,
            workspace: Workspace::Partner,
            roles: ['service_partner'],
            extraPermissions: [],
            title: null,
            partnerId: $partnerId,
            avatarColor: $avatarColor,
        );

        return ['user' => $user, 'token' => $token];
    }

    /** Sends the invitation email. Failures are logged, not thrown: the invite can be resent. */
    public static function sendEmail(User $user, string $token): void
    {
        try {
            Mail::to($user->email)->send(new InvitationMail($user->name, Invitations::link($token), $user->isPartnerUser()));
        } catch (Throwable $e) {
            Log::error('Invitation email failed', ['user_id' => $user->id, 'exception' => $e->getMessage()]);
            report($e);
        }
    }

    /**
     * Optional staff contact number: a 10-digit Indian mobile (stored as +91…)
     * or an international number starting with +. Empty means none.
     */
    public static function phone(mixed $phone): ?string
    {
        if ($phone === null || (is_string($phone) && trim($phone) === '')) {
            return null;
        }
        if (! is_string($phone)) {
            HttpError::throw(422, 'Enter a valid phone number.', ['phone' => ['Invalid']]);
        }
        $digits = preg_replace('/[\s\-().]/', '', $phone) ?? '';
        if (preg_match('/^(?:\+?91)?([6-9]\d{9})$/', $digits, $m) === 1) {
            return '+91'.$m[1];
        }
        if (preg_match('/^\+[1-9]\d{7,14}$/', $digits) === 1) {
            return $digits;
        }
        HttpError::throw(422, 'Enter a 10-digit mobile number, or an international number starting with +.', ['phone' => ['Invalid']]);
    }

    public static function name(mixed $name): string
    {
        $name = is_string($name) ? trim($name) : '';
        if ($name === '') {
            HttpError::throw(422, 'Name is required.', ['name' => ['Required']]);
        }
        if (mb_strlen($name) > 120) {
            HttpError::throw(422, 'Use at most 120 characters.', ['name' => ['Too long']]);
        }

        return $name;
    }

    public static function email(mixed $email): string
    {
        $email = is_string($email) ? mb_strtolower(trim($email)) : '';
        if ($email === '' || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            HttpError::throw(422, 'Enter a valid email.', ['email' => ['Invalid']]);
        }

        return $email;
    }

    public static function assertEmailFree(string $email): void
    {
        if (User::query()->where('email', mb_strtolower($email))->exists()) {
            HttpError::throw(409, 'A user with this email already exists.', ['email' => ['Duplicate']]);
        }
    }

    /** @return list<string> */
    public static function stringList(mixed $value, string $field): array
    {
        if ($value === null) {
            return [];
        }
        if (! is_array($value) || count($value) > 100) {
            HttpError::throw(422, 'Send a list of keys.', [$field => ['Invalid']]);
        }
        $out = [];
        foreach ($value as $v) {
            if (! is_string($v) || $v === '' || strlen($v) > 64) {
                HttpError::throw(422, 'Send a list of keys.', [$field => ['Invalid']]);
            }
            $out[] = $v;
        }

        return array_values(array_unique($out));
    }

    /**
     * @param  list<string>  $roles
     * @param  list<string>  $extraPermissions
     * @return array{0: User, 1: string}
     */
    private function create(
        User $actor,
        string $name,
        string $email,
        Workspace $workspace,
        array $roles,
        array $extraPermissions,
        ?string $title,
        ?string $partnerId,
        ?string $avatarColor,
        ?string $phone = null,
    ): array {
        try {
            return DB::transaction(function () use ($actor, $name, $email, $workspace, $roles, $extraPermissions, $title, $partnerId, $avatarColor, $phone): array {
                $user = User::query()->create([
                    'name' => $name,
                    'email' => $email,
                    // Unusable until the invitation is accepted.
                    'password' => Hash::make(Str::random(64)),
                    'title' => $title,
                    'phone' => $phone,
                    'status' => UserStatus::Invited,
                    'workspace' => $workspace,
                    'partner_id' => $partnerId,
                    'avatar_color' => $avatarColor ?? AvatarPalette::pick(User::query()->count()),
                    'invited_by' => $actor->id,
                ]);
                $user->syncRoleKeys($roles);
                if ($extraPermissions !== []) {
                    $user->syncExtraPermissions($extraPermissions);
                }

                $token = Invitations::issue($user, $actor);

                Audit::record('user.invited', $user, after: array_filter([
                    'roles' => $roles,
                    'extraPermissions' => $extraPermissions !== [] ? $extraPermissions : null,
                    'partnerId' => $partnerId,
                ], fn ($v) => $v !== null), entityLabel: $user->name);

                return [$user, $token];
            });
        } catch (UniqueConstraintViolationException) {
            HttpError::throw(409, 'A user with this email already exists.', ['email' => ['Duplicate']]);
        }
    }
}
