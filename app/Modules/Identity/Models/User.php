<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Modules\Identity\Domain\Permissions;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Partners\Models\ServicePartner;
use App\Shared\Models\Concerns\HasVersion;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A staff (workspace `internal`) or partner (workspace `partner`) console login.
 *
 * @property string $id
 * @property string $email
 * @property string $password
 * @property string $name
 * @property string|null $title
 * @property string|null $phone
 * @property UserStatus $status
 * @property Workspace $workspace
 * @property string|null $partner_id
 * @property string $avatar_color
 * @property string|null $mfa_secret
 * @property Carbon|null $mfa_confirmed_at
 * @property int|null $mfa_last_timestep
 * @property string|null $invited_by
 * @property Carbon|null $last_active_at
 * @property int $session_generation
 * @property-read ServicePartner|null $partner
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasUlids;
    use HasVersion;

    protected $table = 'users';

    protected $guarded = ['id', 'version'];

    protected $hidden = ['password', 'remember_token', 'mfa_secret'];

    /** @var list<string>|null */
    private ?array $effectivePermissionsCache = null;

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'status' => UserStatus::class,
            'workspace' => Workspace::class,
            'mfa_secret' => 'encrypted',
            'mfa_confirmed_at' => 'datetime',
            'mfa_last_timestep' => 'integer',
            'last_active_at' => 'datetime',
            'session_generation' => 'integer',
            'version' => 'integer',
        ];
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles', 'user_id', 'role_id');
    }

    /** @return BelongsTo<ServicePartner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(ServicePartner::class, 'partner_id');
    }

    /** @return list<string> */
    public function extraPermissions(): array
    {
        /** @var list<string> $perms */
        $perms = DB::table('user_extra_permissions')
            ->where('user_id', $this->id)
            ->orderBy('permission')
            ->pluck('permission')
            ->all();

        return $perms;
    }

    /**
     * Union of every role's permissions plus the user's extra permissions
     * (`effectivePermissions`, console `server/core.ts`). Unknown keys are dropped.
     *
     * @return list<string>
     */
    public function effectivePermissions(): array
    {
        if ($this->effectivePermissionsCache !== null) {
            return $this->effectivePermissionsCache;
        }

        /** @var list<string> $fromRoles */
        $fromRoles = DB::table('role_permissions')
            ->join('user_roles', 'user_roles.role_id', '=', 'role_permissions.role_id')
            ->where('user_roles.user_id', $this->id)
            ->pluck('role_permissions.permission')
            ->all();

        $all = array_unique([...$fromRoles, ...$this->extraPermissions()]);
        $known = array_values(array_filter(Permissions::keys(), fn (string $p): bool => in_array($p, $all, true)));

        return $this->effectivePermissionsCache = $known;
    }

    /** Any one of the given permissions is enough (`requirePerm`). */
    public function hasAnyPermission(string ...$permissions): bool
    {
        $mine = $this->effectivePermissions();
        foreach ($permissions as $p) {
            if (in_array($p, $mine, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $roleKeys
     */
    public function syncRoleKeys(array $roleKeys): void
    {
        $ids = Role::query()->whereIn('key', $roleKeys)->pluck('id')->all();
        $this->roles()->sync($ids);
        $this->effectivePermissionsCache = null;
    }

    /**
     * @param  list<string>  $permissions
     */
    public function syncExtraPermissions(array $permissions): void
    {
        DB::table('user_extra_permissions')->where('user_id', $this->id)->delete();
        foreach (array_unique($permissions) as $p) {
            DB::table('user_extra_permissions')->insert(['user_id' => $this->id, 'permission' => $p]);
        }
        $this->effectivePermissionsCache = null;
    }

    public function mfaEnabled(): bool
    {
        return $this->mfa_confirmed_at !== null && $this->mfa_secret !== null;
    }

    /** Design § 8: TOTP MFA is mandatory for staff, optional for partners. */
    public function mfaRequired(): bool
    {
        return $this->workspace === Workspace::Internal || $this->mfaEnabled();
    }

    public function isPartnerUser(): bool
    {
        return $this->workspace === Workspace::Partner;
    }
}
