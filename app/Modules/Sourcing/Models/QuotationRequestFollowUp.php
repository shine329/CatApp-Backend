<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A staff follow-up on a quotation request (append-only; API
 * `followUps: [{at, byId, note?}]`).
 *
 * @property string $id
 * @property string $quotation_request_id
 * @property string $by_id
 * @property string|null $note
 * @property Carbon $created_at
 */
class QuotationRequestFollowUp extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'quotation_request_follow_ups';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('quotation_request_follow_ups is append-only.');
        });
        static::deleting(function (): never {
            throw new LogicException('quotation_request_follow_ups is append-only.');
        });
    }
}
