<?php

declare(strict_types=1);

namespace App\Shared\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $actor
 * @property string $route
 * @property string $key
 * @property string $fingerprint
 * @property int|null $response_status
 * @property string|null $response_body
 * @property array<string, string>|null $response_headers
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 */
final class IdempotencyKey extends Model
{
    use Prunable;

    public const UPDATED_AT = null;

    protected $table = 'idempotency_keys';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'response_status' => 'integer',
            'response_headers' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('expires_at', '<', Carbon::now());
    }
}
