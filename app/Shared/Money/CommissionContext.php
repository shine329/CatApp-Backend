<?php

declare(strict_types=1);

namespace App\Shared\Money;

/**
 * Inputs of `CommissionResolver::resolve()` (console `resolveCommission` ctx).
 *
 * Rules are plain arrays so the resolver stays pure; build them from models
 * with `Quotations\Models\CommissionRule::toResolverRule()`.
 *
 * @phpstan-type ResolverRule array{id: string, scope: string, serviceCategoryId?: string|null, partnerId?: string|null, model: string, rateBp?: int|null, fixedFee?: int|null, active: bool, effectiveFrom: string}
 * @phpstan-type Agreement array{model: string, rateBp?: int|null, fixedFee?: int|null, effectiveFrom: string}
 * @phpstan-type Override array{model: string, rateBp?: int|null, fixedFee?: int|null}
 */
final class CommissionContext
{
    /**
     * @param  list<ResolverRule>  $rules
     * @param  Agreement|null  $partnerAgreement  the partner's current commission agreement (M1 `commission_agreements`: greatest `effective_from ≤ onDate`)
     * @param  Override|null  $override  booking override (unused in M2)
     * @param  string  $onDate  IST `yyyy-MM-dd`
     */
    public function __construct(
        public readonly array $rules,
        public readonly string $onDate,
        public readonly ?string $partnerId = null,
        public readonly ?array $partnerAgreement = null,
        public readonly ?string $serviceCategoryId = null,
        public readonly ?array $override = null,
    ) {}
}
