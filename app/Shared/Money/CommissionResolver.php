<?php

declare(strict_types=1);

namespace App\Shared\Money;

/**
 * Port of the console `commission.ts` (M2 spec § 3.3). Most specific wins:
 * booking override > partner rule > partner agreement > service-category
 * rule > default rule > none. Only active rules with `effectiveFrom ≤ onDate`
 * count; within one scope the latest `effectiveFrom` wins (addition: the
 * console takes the first found).
 *
 * @phpstan-import-type ResolverRule from CommissionContext
 */
final class CommissionResolver
{
    public static function resolve(int $basis, CommissionContext $ctx): CommissionResult
    {
        $compute = fn (string $model, ?int $rate, ?int $fixed): int => $model === 'percentage'
            ? Money::percentOf($basis, $rate ?? 0)
            : min($fixed ?? 0, $basis);

        if ($ctx->override !== null) {
            $o = $ctx->override;

            return new CommissionResult($compute($o['model'], $o['rateBp'] ?? null, $o['fixedFee'] ?? null), 'booking_override', $o['model'], $o['rateBp'] ?? null);
        }

        $active = array_values(array_filter(
            $ctx->rules,
            fn (array $r): bool => $r['active'] && $r['effectiveFrom'] <= $ctx->onDate,
        ));

        $fromRule = fn (array $r, string $source): CommissionResult => new CommissionResult(
            $compute($r['model'], $r['rateBp'] ?? null, $r['fixedFee'] ?? null),
            $source,
            $r['model'],
            $r['rateBp'] ?? null,
            $r['id'],
        );

        if ($ctx->partnerId !== null) {
            $rule = self::latest($active, fn (array $r): bool => $r['scope'] === 'partner' && ($r['partnerId'] ?? null) === $ctx->partnerId);
            if ($rule !== null) {
                return $fromRule($rule, 'partner_agreement');
            }
        }

        $a = $ctx->partnerAgreement;
        if ($a !== null && $a['effectiveFrom'] <= $ctx->onDate) {
            return new CommissionResult($compute($a['model'], $a['rateBp'] ?? null, $a['fixedFee'] ?? null), 'partner_agreement', $a['model'], $a['rateBp'] ?? null);
        }

        if ($ctx->serviceCategoryId !== null) {
            $rule = self::latest($active, fn (array $r): bool => $r['scope'] === 'service_category' && ($r['serviceCategoryId'] ?? null) === $ctx->serviceCategoryId);
            if ($rule !== null) {
                return $fromRule($rule, 'service_category');
            }
        }

        $rule = self::latest($active, fn (array $r): bool => $r['scope'] === 'default');
        if ($rule !== null) {
            return $fromRule($rule, 'default');
        }

        return new CommissionResult(0, 'none', 'percentage', 0);
    }

    /** Default customer price under "commission on top": payable + commission. */
    public static function defaultCustomerPrice(int $partnerPayable, int $commission): int
    {
        return $partnerPayable + $commission;
    }

    /** Margin in basis points of the customer price (0 when the price is 0). */
    public static function marginBp(int $revenue, int $customerPrice): int
    {
        return $customerPrice > 0 ? Money::divRoundHalfUp($revenue * 10000, $customerPrice) : 0;
    }

    /**
     * The matching rule with the latest `effectiveFrom` (first listed on a tie).
     *
     * @param  list<ResolverRule>  $rules
     * @param  callable(ResolverRule): bool  $match
     * @return ResolverRule|null
     */
    private static function latest(array $rules, callable $match): ?array
    {
        $best = null;
        foreach ($rules as $r) {
            if ($match($r) && ($best === null || $r['effectiveFrom'] > $best['effectiveFrom'])) {
                $best = $r;
            }
        }

        return $best;
    }
}
