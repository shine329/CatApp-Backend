<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $phone_hash
 * @property string $phone_e164
 * @property string $code_hash
 * @property int $attempts
 * @property Carbon $expires_at
 * @property Carbon $resend_at
 * @property Carbon|null $consumed_at
 * @property string|null $ip
 * @property Carbon|null $created_at
 */
class OtpChallenge extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'otp_challenges';

    protected $guarded = ['id'];

    protected $hidden = ['code_hash', 'phone_e164'];

    protected function casts(): array
    {
        return [
            'phone_e164' => 'encrypted',
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'resend_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }
}
