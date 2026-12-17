<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Models;

use App\Modules\Partners\Domain\CommissionModel;
use App\Modules\Quotations\Domain\CommissionScope;
use App\Shared\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A commission rule (M2 spec § 1.2, § 3.3). Morph alias `commission_rule`.
 *
 * @property string $id
 * @property CommissionScope $scope
 * @property string|null $service_category_id when scope = service_category
 * @property string|null $partner_id when scope = partner
 * @property CommissionModel $model
 * @property int|null $rate_bp 0–5000 when percentage
 * @property int|null $fixed_fee paise, when fixed_fee
 * @property bool $active
 * @property Carbon $effective_from
 * @property string|null $notes
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @phpstan-import-type ResolverRule from \App\Shared\Money\CommissionContext
 */
class CommissionRule extends Model
{
    use HasUlids;
    use HasVersion;

    public const NOT_FOUND = 'Commission rule not found.';

    protected $table = 'commission_rules';

    protected $guarded = ['id', 'version'];

    protected $attributes = [
        'active' => true,
    ];

    protected function casts(): array
    {
        return [
            'scope' => CommissionScope::class,
            'model' => CommissionModel::class,
            'rate_bp' => 'integer',
            'fixed_fee' => 'integer',
            'active' => 'boolean',
            'effective_from' => 'date',
            'version' => 'integer',
        ];
    }

    /**
     * The plain rule `CommissionResolver` takes (via `CommissionContext::$rules`).
     *
     * @return ResolverRule
     */
    public function toResolverRule(): array
    {
        return [
            'id' => $this->id,
            'scope' => $this->scope->value,
            'serviceCategoryId' => $this->service_category_id,
            'partnerId' => $this->partner_id,
            'model' => $this->model->value,
            'rateBp' => $this->rate_bp,
            'fixedFee' => $this->fixed_fee,
            'active' => $this->active,
            'effectiveFrom' => $this->effective_from->toDateString(),
        ];
    }
}
