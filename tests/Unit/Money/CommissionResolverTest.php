<?php

declare(strict_types=1);

use App\Shared\Money\CommissionContext;
use App\Shared\Money\CommissionResolver;

/* Golden tests from the console `commission.spec.ts` (M2 spec § 3.3). */

/** @return list<array<string, mixed>> */
function moneyCommissionRules(): array
{
    return [
        ['id' => 'r-def', 'scope' => 'default', 'model' => 'percentage', 'rateBp' => 1200, 'active' => true, 'effectiveFrom' => '2020-01-01'],
        ['id' => 'r-cat', 'scope' => 'service_category', 'serviceCategoryId' => 'catering', 'model' => 'percentage', 'rateBp' => 1000, 'active' => true, 'effectiveFrom' => '2020-01-01'],
        ['id' => 'r-tr', 'scope' => 'service_category', 'serviceCategoryId' => 'transport', 'model' => 'fixed_fee', 'fixedFee' => 150_000, 'active' => true, 'effectiveFrom' => '2020-01-01'],
        ['id' => 'r-future', 'scope' => 'service_category', 'serviceCategoryId' => 'photography', 'model' => 'percentage', 'rateBp' => 9900, 'active' => true, 'effectiveFrom' => '2999-01-01'],
    ];
}

function moneyCommissionCtx(array $o = []): CommissionContext
{
    return new CommissionContext(
        rules: $o['rules'] ?? moneyCommissionRules(),
        onDate: $o['onDate'] ?? '2026-12-01',
        partnerId: $o['partnerId'] ?? null,
        partnerAgreement: $o['partnerAgreement'] ?? null,
        serviceCategoryId: $o['serviceCategoryId'] ?? null,
        override: $o['override'] ?? null,
    );
}

it('uses the most specific rule', function () {
    $def = CommissionResolver::resolve(1_000_000, moneyCommissionCtx());
    expect($def->source)->toBe('default')
        ->and($def->amount)->toBe(120_000)
        ->and($def->ruleId)->toBe('r-def')
        ->and($def->label())->toBe('default · 12%');

    $cat = CommissionResolver::resolve(1_000_000, moneyCommissionCtx(['serviceCategoryId' => 'catering']));
    expect($cat->source)->toBe('service_category')
        ->and($cat->amount)->toBe(100_000)
        ->and($cat->label())->toBe('service category · 10%');
});

it('ignores rules that are not yet effective or inactive', function () {
    expect(CommissionResolver::resolve(1_000_000, moneyCommissionCtx(['serviceCategoryId' => 'photography']))->ruleId)->toBe('r-def');

    $rules = moneyCommissionRules();
    $rules[1]['active'] = false;
    expect(CommissionResolver::resolve(1_000_000, moneyCommissionCtx(['rules' => $rules, 'serviceCategoryId' => 'catering']))->ruleId)->toBe('r-def');
});

it('prefers the partner agreement and then a booking override', function () {
    $agreement = ['model' => 'percentage', 'rateBp' => 900, 'effectiveFrom' => '2020-01-01'];
    $p = CommissionResolver::resolve(1_000_000, moneyCommissionCtx(['partnerId' => 'p1', 'partnerAgreement' => $agreement, 'serviceCategoryId' => 'catering']));
    expect($p->amount)->toBe(90_000)
        ->and($p->source)->toBe('partner_agreement')
        ->and($p->ruleId)->toBeNull();

    $o = CommissionResolver::resolve(1_000_000, moneyCommissionCtx(['partnerId' => 'p1', 'partnerAgreement' => $agreement, 'override' => ['model' => 'fixed_fee', 'fixedFee' => 5_000]]));
    expect($o->source)->toBe('booking_override')
        ->and($o->amount)->toBe(5_000)
        ->and($o->label())->toBe('booking override');

    // A future agreement does not count yet.
    $future = CommissionResolver::resolve(1_000_000, moneyCommissionCtx(['partnerId' => 'p1', 'partnerAgreement' => [...$agreement, 'effectiveFrom' => '2027-01-01'], 'serviceCategoryId' => 'catering']));
    expect($future->source)->toBe('service_category');
});

it('puts a partner rule above the agreement and picks the latest rule of a scope', function () {
    $rules = [
        ...moneyCommissionRules(),
        ['id' => 'r-p-old', 'scope' => 'partner', 'partnerId' => 'p1', 'model' => 'percentage', 'rateBp' => 700, 'active' => true, 'effectiveFrom' => '2021-01-01'],
        ['id' => 'r-p-new', 'scope' => 'partner', 'partnerId' => 'p1', 'model' => 'percentage', 'rateBp' => 800, 'active' => true, 'effectiveFrom' => '2025-01-01'],
        ['id' => 'r-p-other', 'scope' => 'partner', 'partnerId' => 'p2', 'model' => 'percentage', 'rateBp' => 100, 'active' => true, 'effectiveFrom' => '2026-01-01'],
    ];
    $r = CommissionResolver::resolve(1_000_000, moneyCommissionCtx(['rules' => $rules, 'partnerId' => 'p1', 'partnerAgreement' => ['model' => 'percentage', 'rateBp' => 900, 'effectiveFrom' => '2020-01-01']]));
    expect($r->ruleId)->toBe('r-p-new')
        ->and($r->source)->toBe('partner_agreement')
        ->and($r->amount)->toBe(80_000);
});

it('caps a fixed fee at the basis and falls back to none', function () {
    expect(CommissionResolver::resolve(100_000, moneyCommissionCtx(['serviceCategoryId' => 'transport']))->amount)->toBe(100_000);
    $none = CommissionResolver::resolve(100_000, moneyCommissionCtx(['rules' => []]));
    expect($none->toArray())->toBe(['amount' => 0, 'ruleId' => null, 'source' => 'none', 'model' => 'percentage', 'rateBp' => 0]);
});

it('prices for the customer as payable + commission and computes margins', function () {
    expect(CommissionResolver::defaultCustomerPrice(1_000_000, 120_000))->toBe(1_120_000)
        ->and(CommissionResolver::marginBp(120_000, 1_120_000))->toBe(1071)
        ->and(CommissionResolver::marginBp(5, 0))->toBe(0);
});
