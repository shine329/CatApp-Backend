<?php

declare(strict_types=1);

use App\Shared\Money\QuotationCalculator;

/*
 * Golden tests from the console `quotation-calculator.spec.ts` (M2 spec § 3.2)
 * plus the submission messages.
 */

/** @return array<string, mixed> the spec's golden `QuotationContent` */
function moneyQuotationContent(array $over = []): array
{
    return [
        'packageName' => 'Classic', 'description' => '', 'inclusions' => [], 'exclusions' => [], 'terms' => '', 'cancellationTerms' => '',
        'validUntil' => '2099-01-01', 'availabilityConfirmed' => true,
        'items' => [
            ['id' => 'a', 'name' => 'Veg buffet', 'method' => 'per_plate', 'quantity' => 200, 'unit' => 'plate', 'unitPrice' => 45_000, 'taxBp' => 500],
            ['id' => 'b', 'name' => 'Live counter', 'method' => 'fixed', 'quantity' => 1, 'unit' => 'lot', 'unitPrice' => 1_500_000, 'taxBp' => 1800, 'discountBp' => 1000],
        ],
        'charges' => [['id' => 'c', 'kind' => 'transportation', 'label' => 'Transport', 'amount' => 300_000, 'taxBp' => 1800]],
        'complimentary' => [['id' => 'x', 'title' => 'Welcome drink', 'indicativeValue' => 50_000]],
        'optional' => [['id' => 'o', 'title' => 'Dessert bar', 'price' => 400_000, 'taxBp' => 1800]],
        'advance' => ['basisPoints' => 3000, 'dueDays' => 3],
        ...$over,
    ];
}

it('computes line, charge and tax totals exactly', function () {
    $b = QuotationCalculator::calculate(moneyQuotationContent());
    expect($b['itemsBase'])->toBe(10_500_000)
        ->and($b['lineDiscounts'])->toBe(150_000)
        ->and($b['itemsNet'])->toBe(10_350_000)
        ->and($b['itemsTax'])->toBe(450_000 + 243_000)
        ->and($b['charges'])->toBe(300_000)
        ->and($b['chargesTax'])->toBe(54_000)
        ->and($b['total'])->toBe(11_397_000)
        ->and($b['baseTotal'])->toBe(11_397_000)
        ->and($b['taxTotal'])->toBe(747_000)
        ->and($b['discountTotal'])->toBe(150_000)
        ->and($b['lines'][0])->toBe(['id' => 'a', 'base' => 9_000_000, 'lineDiscount' => 0, 'quotationDiscountShare' => 0, 'taxable' => 9_000_000, 'tax' => 450_000, 'total' => 9_450_000])
        ->and($b['lines'][1])->toBe(['id' => 'b', 'base' => 1_500_000, 'lineDiscount' => 150_000, 'quotationDiscountShare' => 0, 'taxable' => 1_350_000, 'tax' => 243_000, 'total' => 1_593_000]);
});

it('never adds complimentary items to the total', function () {
    $b = QuotationCalculator::calculate(moneyQuotationContent());
    expect($b['complimentaryValue'])->toBe(50_000)
        ->and($b['total'])->toBe($b['baseTotal']);
});

it('adds optional extras only when selected', function () {
    $with = QuotationCalculator::calculate(moneyQuotationContent(), ['o']);
    expect($with['total'] - 11_397_000)->toBe(472_000)
        ->and($with['baseTotal'])->toBe(11_397_000)
        ->and($with['total'])->toBe(11_869_000)
        ->and($with['extrasAmount'])->toBe(400_000)
        ->and($with['extrasTax'])->toBe(72_000)
        ->and($with['selectedExtras'])->toHaveCount(1);
    expect(QuotationCalculator::calculate(moneyQuotationContent(), ['nope'])['total'])->toBe(11_397_000);
});

it('spreads a quotation discount before tax and caps it', function () {
    $b = QuotationCalculator::calculate(moneyQuotationContent(['discount' => ['label' => 'Festive', 'type' => 'flat', 'value' => 1_000_000]]));
    expect($b['quotationDiscount'])->toBe(1_000_000)
        ->and(array_column($b['lines'], 'quotationDiscountShare'))->toBe([869_565, 130_435])
        ->and(array_sum(array_column($b['lines'], 'quotationDiscountShare')))->toBe(1_000_000);

    $capped = QuotationCalculator::calculate(moneyQuotationContent(['discount' => ['label' => 'x', 'type' => 'flat', 'value' => 999_999_999]]));
    expect($capped['itemsNet'])->toBe(0)
        ->and($capped['quotationDiscount'])->toBe(10_350_000);

    $percent = QuotationCalculator::calculate(moneyQuotationContent(['discount' => ['label' => 'x', 'type' => 'percent', 'value' => 1000]]));
    expect($percent['quotationDiscount'])->toBe(1_035_000);
});

it('computes advance and balance, capped at total', function () {
    $b = QuotationCalculator::calculate(moneyQuotationContent());
    expect($b['advance'])->toBe(3_419_100)
        ->and($b['advance'] + $b['balance'])->toBe($b['total']);

    $fixed = QuotationCalculator::calculate(moneyQuotationContent(['advance' => ['fixedAmount' => 999_999_999, 'dueDays' => 3]]));
    expect($fixed['advance'])->toBe($fixed['total'])
        ->and($fixed['balance'])->toBe(0);

    $none = QuotationCalculator::calculate(moneyQuotationContent(['advance' => ['dueDays' => 0]]));
    expect($none['advance'])->toBe(0);
});

it('keeps advance + balance = total and excludes complimentary values (property)', function () {
    mt_srand(17122026);
    for ($run = 0; $run < 100; $run++) {
        $items = [];
        for ($i = 0, $n = mt_rand(1, 5); $i < $n; $i++) {
            $items[] = ['id' => "i{$i}", 'name' => 'x', 'quantity' => mt_rand(1, 500) / (mt_rand(0, 1) ? 1 : 4), 'unitPrice' => mt_rand(0, 5_000_000), 'discountBp' => mt_rand(0, 10000), 'taxBp' => mt_rand(0, 5000)];
        }
        $content = moneyQuotationContent([
            'items' => $items,
            'discount' => ['label' => 'd', 'type' => mt_rand(0, 1) ? 'flat' : 'percent', 'value' => mt_rand(0, 2_000_000)],
            'complimentary' => [['id' => 'c', 'title' => 'c', 'indicativeValue' => mt_rand(0, 9_000_000)]],
            'advance' => mt_rand(0, 1) ? ['basisPoints' => mt_rand(0, 10000), 'dueDays' => 1] : ['fixedAmount' => mt_rand(0, 9_000_000), 'dueDays' => 1],
        ]);
        $b = QuotationCalculator::calculate($content, ['o']);
        $without = QuotationCalculator::calculate([...$content, 'complimentary' => []], ['o']);
        expect($b['advance'] + $b['balance'])->toBe($b['total'])
            ->and($b['total'])->toBe($without['total'])
            ->and($b['quotationDiscount'])->toBe(array_sum(array_column($b['lines'], 'quotationDiscountShare')));
    }
});

it('validates submissions with the console messages, in order', function () {
    expect(QuotationCalculator::validate(moneyQuotationContent(), '2026-12-17'))->toBe([]);

    $bad = moneyQuotationContent([
        'packageName' => '  ',
        'items' => [['id' => 'a', 'name' => '', 'quantity' => 0, 'unitPrice' => -1, 'discountBp' => 10001, 'taxBp' => 5001]],
        'charges' => [['id' => 'c', 'kind' => 'other', 'label' => 'x', 'amount' => -5, 'taxBp' => 6000]],
        'optional' => [['id' => 'o', 'title' => '', 'price' => 0, 'taxBp' => -1]],
        'complimentary' => [['id' => 'x', 'title' => '']],
        'validUntil' => '2026-12-16',
        'availabilityConfirmed' => false,
        'advance' => ['basisPoints' => 10001, 'fixedAmount' => -1, 'dueDays' => 3],
        'discount' => ['label' => 'x', 'type' => 'percent', 'value' => 10001],
    ]);
    expect(QuotationCalculator::validate($bad, '2026-12-17'))->toBe([
        'Package name is required.',
        'Item 1: name is required.',
        'Item 1: quantity must be greater than zero.',
        'Item 1: unit price is invalid.',
        'Item 1: discount must be 0–100%.',
        'Item 1: tax rate must be 0–50%.',
        'Charge 1: amount cannot be negative.',
        'Charge 1: tax rate must be 0–50%.',
        'Optional extra 1: title is required.',
        'Optional extra 1: price must be greater than zero.',
        'Optional extra 1: tax rate must be 0–50%.',
        'Complimentary extra 1: title is required.',
        'Validity date must be today or later.',
        'Confirm your availability for the event date.',
        'Advance must be 0–100%.',
        'Advance amount cannot be negative.',
        'Quotation discount must be 0–100%.',
    ]);

    expect(QuotationCalculator::validate(moneyQuotationContent(['items' => [], 'validUntil' => '2026-12-17']), '2026-12-17'))
        ->toBe(['Add at least one priced item.']);
    expect(QuotationCalculator::validate(moneyQuotationContent(['items' => [['id' => 'a', 'name' => 'x', 'quantity' => 1, 'unitPrice' => 1.5]]]), '2026-12-17'))
        ->toBe(['Item 1: unit price is invalid.']);
});
