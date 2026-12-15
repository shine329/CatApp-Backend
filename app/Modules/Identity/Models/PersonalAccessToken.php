<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * Sanctum token bound to a device (design § 6.1).
 *
 * @property string|null $device_id
 * @property Carbon|null $expires_at
 */
class PersonalAccessToken extends SanctumToken
{
    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
