<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $user_id
 * @property bool $enrollment
 * @property int $attempts
 * @property Carbon $expires_at
 * @property Carbon|null $consumed_at
 * @property string|null $ip
 * @property-read User $user
 */
class MfaChallenge extends Model
{
    use HasUlids;

    public const MAX_ATTEMPTS = 5;

    public const TTL_MINUTES = 5;

    protected $table = 'mfa_challenges';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'enrollment' => 'boolean',
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
