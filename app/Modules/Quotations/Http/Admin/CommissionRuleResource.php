<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Http\Admin;

use App\Modules\Quotations\Models\CommissionRule;

/** Console `CommissionRule` (spec § 4.4). */
final class CommissionRuleResource
{
    /** @return array<string, mixed> */
    public static function of(CommissionRule $r): array
    {
        return array_filter([
            'id' => $r->id,
            'scope' => $r->scope->value,
            'serviceCategoryId' => $r->service_category_id,
            'partnerId' => $r->partner_id,
            'model' => $r->model->value,
            'rateBp' => $r->rate_bp,
            'fixedFee' => $r->fixed_fee,
            'active' => $r->active,
            'effectiveFrom' => $r->effective_from->toDateString(),
            'notes' => $r->notes,
            'version' => $r->version,
        ], fn ($x) => $x !== null);
    }
}
