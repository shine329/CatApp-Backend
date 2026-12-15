<?php

declare(strict_types=1);

namespace App\Modules\Partners\Models;

use App\Modules\Partners\Domain\CommissionModel;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $partner_id
 * @property CommissionModel $model
 * @property int|null $rate_bp
 * @property int|null $fixed_fee
 * @property string|null $notes
 * @property Carbon $effective_from
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CommissionAgreement extends Model
{
    use HasUlids;

    protected $table = 'commission_agreements';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'model' => CommissionModel::class,
            'rate_bp' => 'integer',
            'fixed_fee' => 'integer',
            'effective_from' => 'date',
        ];
    }

    /**
     * Console `CommissionAgreement`.
     *
     * @return array<string, mixed>
     */
    public function toApi(): array
    {
        return array_filter([
            'model' => $this->model->value,
            'rate' => $this->rate_bp,
            'fixedFee' => $this->fixed_fee,
            'notes' => $this->notes,
            'effectiveFrom' => $this->effective_from->toDateString(),
        ], fn ($v) => $v !== null);
    }
}
