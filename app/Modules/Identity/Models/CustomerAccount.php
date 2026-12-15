<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Shared\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * Mobile sign-in identity (design § 6.1). Authenticates only through the
 * `customer` guard (Sanctum bearer tokens), never through a session.
 *
 * @property string $id
 * @property string $phone_e164
 * @property string $phone_hash
 * @property string $status
 * @property Carbon|null $last_login_at
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CustomerAccount extends Authenticatable
{
    use HasApiTokens;
    use HasUlids;
    use HasVersion;

    protected $table = 'customer_accounts';

    protected $guarded = ['id', 'version'];

    protected $hidden = ['phone_e164', 'phone_hash'];

    protected function casts(): array
    {
        return [
            'phone_e164' => 'encrypted',
            'last_login_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** Customers have no password; the session guards never use this model. */
    public function getAuthPassword(): string
    {
        return '';
    }

    /** @return MorphMany<Device, $this> */
    public function devices(): MorphMany
    {
        return $this->morphMany(Device::class, 'owner');
    }
}
