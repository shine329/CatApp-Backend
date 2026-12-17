<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Models;

use App\Modules\Quotations\Domain\PricingStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The customer price of a quotation version (M2 spec § 1.2). At most one
 * `active` and one `pending_approval` per quotation; `checker_id` is never
 * the maker (DB check). API `approvedById` = `checker_id ?? (active ? maker_id : null)`.
 *
 * @property string $id
 * @property string $quotation_id
 * @property int $quotation_version
 * @property int $partner_payable
 * @property int $commission may be negative with `pricing.override`
 * @property int $customer_price
 * @property int $platform_revenue may be negative with `pricing.override`
 * @property string $commission_source booking_override, partner_agreement, service_category, default, none, manual
 * @property string|null $commission_rule_id
 * @property bool $override
 * @property string|null $override_reason
 * @property PricingStatus $status
 * @property string $maker_id API `setById`
 * @property string $maker_name API `setByName`
 * @property string|null $checker_id second person who decided a pending override
 * @property Carbon|null $decided_at
 * @property string|null $decided_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Quotation $quotation
 */
class PricingDecision extends Model
{
    use HasUlids;

    protected $table = 'pricing_decisions';

    protected $guarded = ['id'];

    protected $attributes = [
        'override' => false,
    ];

    protected function casts(): array
    {
        return [
            'quotation_version' => 'integer',
            'partner_payable' => 'integer',
            'commission' => 'integer',
            'customer_price' => 'integer',
            'platform_revenue' => 'integer',
            'override' => 'boolean',
            'status' => PricingStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Quotation, $this> */
    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    /** API `approvedById` (spec § 1.2 CONFLICT resolution). */
    public function approvedById(): ?string
    {
        return $this->checker_id ?? ($this->status === PricingStatus::Active ? $this->maker_id : null);
    }
}
