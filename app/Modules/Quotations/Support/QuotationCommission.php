<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Partners\Models\CommissionAgreement;
use App\Modules\Quotations\Models\CommissionRule;
use App\Shared\Money\CommissionContext;
use App\Shared\Money\CommissionResolver;
use App\Shared\Money\CommissionResult;

/**
 * Resolves the commission on a quotation amount (spec § 3.3): every commission
 * rule, the partner's agreement in force on the date (greatest
 * `effective_from ≤ onDate`), and the service category.
 */
final class QuotationCommission
{
    public static function resolve(int $basis, string $partnerId, string $serviceCategoryId, string $onDate): CommissionResult
    {
        $rules = [];
        foreach (CommissionRule::query()->orderBy('effective_from')->orderBy('id')->get() as $rule) {
            $rules[] = $rule->toResolverRule();
        }

        $agreement = CommissionAgreement::query()
            ->where('partner_id', $partnerId)
            ->whereDate('effective_from', '<=', $onDate)
            ->orderByDesc('effective_from')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        return CommissionResolver::resolve($basis, new CommissionContext(
            rules: $rules,
            onDate: $onDate,
            partnerId: $partnerId,
            partnerAgreement: $agreement === null ? null : [
                'model' => $agreement->model->value,
                'rateBp' => $agreement->rate_bp,
                'fixedFee' => $agreement->fixed_fee,
                'effectiveFrom' => $agreement->effective_from->toDateString(),
            ],
            serviceCategoryId: $serviceCategoryId,
        ));
    }
}
