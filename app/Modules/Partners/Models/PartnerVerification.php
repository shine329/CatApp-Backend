<?php

declare(strict_types=1);

namespace App\Modules\Partners\Models;

use App\Modules\Partners\Domain\VerificationAction;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Verification history row. Append-only (model guard + PostgreSQL trigger).
 *
 * @property string $id
 * @property string $partner_id
 * @property VerificationAction $action
 * @property string|null $note
 * @property string|null $by_id
 * @property string $by_name
 * @property Carbon $at
 */
class PartnerVerification extends Model
{
    use HasUlids;

    protected $table = 'partner_verifications';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'action' => VerificationAction::class,
            'at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('partner_verifications is append-only.'));
        static::deleting(fn () => throw new LogicException('partner_verifications is append-only.'));
    }
}
