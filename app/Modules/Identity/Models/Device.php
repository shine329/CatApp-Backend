<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $owner_type
 * @property string $owner_id
 * @property string $installation_id
 * @property string $platform
 * @property string|null $fcm_token
 * @property string|null $app_version
 * @property string|null $device_name
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Device extends Model
{
    use HasUlids;

    public const PLATFORMS = ['android', 'ios', 'web'];

    protected $table = 'devices';

    protected $guarded = ['id'];

    protected $hidden = ['fcm_token'];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return MorphTo<Model, $this> */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }
}
