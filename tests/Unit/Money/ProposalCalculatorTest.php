<?php

declare(strict_types=1);

use App\Shared\Money\ProposalCalculator;
use App\Shared\Money\ProposalValidationContext;

/*
 * Golden tests for the port of the console `proposal-calculator.ts` (M2 spec
 * § 3.4; no console spec file exists, values computed from the algorithm and
 * re-checked by hand), the accepted-line figures and validation messages.
 */

/** @return array<string, mixed> the spec's golden package */
function moneyPackage(array $over = []): array
{
    return [
        'id' => 'pk1', 'tier' => 'premium', 'name' => 'Premium', 'recommended' => true,
        'lines' => [
            ['id' => 'A', 'serviceRequestId' => 'srA', 'serviceCategoryId' => 'catering', 'quotationId' => 'qA', 'quotationVersion' => 1, 'partnerId' => 'pA', 'title' => 'Catering — Malabar', 'inclusions' => [], 'customerAmount' => 1_120_000, 'partnerPayable' => 1_000_000, 'taxIncluded' => 50_000],
            ['id' => 'B', 'serviceRequestId' => 'srB', 'serviceCategoryId' => 'photography', 'quotationId' => 'qB', 'quotationVersion' => 2, 'partnerId' => 'pB', 'title' => 'Photography — Lens', 'inclusions' => [], 'customerAmount' => 560_000, 'partnerPayable' => 500_000, 'taxIncluded' => 0],
        ],
        'discount' => ['label' => 'Bundle', 'type' => 'percent', 'value' => 1000],
        'complimentary' => [['id' => 'c1', 'title' => 'Welcome drink', 'indicativeValue' => 20_000]],
        'optional' => [['id' => 'A:o1', 'title' => 'Dessert bar', 'price' => 100_000, 'taxBp' => 1800]],
        ...$over,
    ];
}

/** @return array<string, mixed> */
function moneyProposalVersion(array $over = []): array
{
    return [
        'version' => 1, 'title' => 'Wedding proposal', 'introduction' => '', 'allowPartialAcceptance' => true,
        'terms' => '', 'cancellationTerms' => '', 'paymentTerms' => '',
        'advance' => ['basisPoints' => 3000, 'dueDays' => 3],
        'validUntil' => '2027-01-15',
        'taxes' => [],
        'packages' => [moneyPackage()],
        ...$over,
    ];
}

it('prices a full package with the package discount', function () {
    $b = ProposalCalculator::calculatePackage(moneyPackage(), moneyProposalVersion());
    expect($b['isFullAcceptance'])->toBeTrue()
        ->and($b['subtotal'])->toBe(1_680_000)
        ->and($b['discount'])->toBe(168_000)
        ->and(array_column($b['lines'], 'discountShare'))->toBe([112_000, 56_000])
        ->and($b['extraTax'])->toBe(0)
        ->and($b['selectedOptional'])->toBe(0)
        ->and($b['total'])->toBe(1_512_000)
        ->and($b['advance'])->toBe(453_600)
        ->and($b['balance'])->toBe(1_058_400)
        ->and($b['partnerPayable'])->toBe(1_500_000)
        ->and($b['expectedRevenue'])->toBe(12_000)
        ->and($b['marginBp'])->toBe(79)
        ->and(array_column($b['lines'], 'payable'))->toBe([1_008_000, 504_000])
        ->and($b['taxIncluded'])->toBe(50_000)
        ->and($b['complimentaryValue'])->toBe(20_000);
});

it('prices a partial selection with an extra and no discount', function () {
    $b = ProposalCalculator::calculatePackage(moneyPackage(), moneyProposalVersion(), ['A'], ['A:o1']);
    expect($b['isFullAcceptance'])->toBeFalse()
        ->and($b['subtotal'])->toBe(1_120_000)
        ->and($b['discount'])->toBe(0)
        ->and($b['selectedOptional'])->toBe(118_000)
        ->and($b['total'])->toBe(1_238_000)
        ->and($b['advance'])->toBe(371_400)
        ->and($b['partnerPayable'])->toBe(1_000_000)
        ->and($b['expectedRevenue'])->toBe(120_000)
        ->and($b['marginBp'])->toBe(969);
});

it('spreads proposal taxes over the discounted lines', function () {
    $b = ProposalCalculator::calculatePackage(moneyPackage(), moneyProposalVersion(['taxes' => [['label' => 'GST', 'basisPoints' => 1800]]]));
    expect($b['subtotal'] - $b['discount'])->toBe(1_512_000)
        ->and($b['extraTax'])->toBe(272_160)
        ->and(array_column($b['lines'], 'taxShare'))->toBe([181_440, 90_720])
        ->and($b['total'])->toBe(1_784_160)
        ->and($b['expectedRevenue'])->toBe(12_000);
});

it('computes the accepted-line figures', function () {
    $lines = ProposalCalculator::acceptedLines(moneyPackage(), moneyProposalVersion(), ['A'], ['A:o1']);
    expect($lines)->toBe([[
        'lineId' => 'A',
        'linePayable' => 1_120_000,
        'optionalIds' => ['A:o1'],
        'extrasAmount' => 118_000,
        'agreedAmount' => 1_238_000,
        'partnerPayable' => 1_118_000,
        'commission' => 120_000,
        'advanceAmount' => 371_400,
    ]]);

    // Full package: per-line percentage advance on the agreed amount.
    $full = ProposalCalculator::acceptedLines(moneyPackage(), moneyProposalVersion());
    expect(array_column($full, 'agreedAmount'))->toBe([1_008_000, 504_000])
        ->and(array_column($full, 'commission'))->toBe([8_000, 4_000])
        ->and(array_column($full, 'advanceAmount'))->toBe([302_400, 151_200]);

    // Fixed advance: the package advance is spread over line payables (extras excluded).
    $fixed = ProposalCalculator::acceptedLines(moneyPackage(), moneyProposalVersion(['advance' => ['fixedAmount' => 100_001, 'dueDays' => 3]]), null, ['A:o1']);
    expect(array_column($fixed, 'advanceAmount'))->toBe([66_667, 33_334])
        ->and(array_sum(array_column($fixed, 'advanceAmount')))->toBe(100_001)
        ->and(array_column($fixed, 'extrasAmount'))->toBe([118_000, 0]);
});

it('rounds the margin like JS Math.round, also for losses', function () {
    // expectedRevenue −5, total 20,000 → −2.5 bp → Math.round = −2 (half-up would give −3).
    $pkg = moneyPackage(['discount' => null, 'lines' => [
        ['id' => 'A', 'serviceRequestId' => 's', 'quotationId' => 'q', 'quotationVersion' => 1, 'title' => 'x', 'customerAmount' => 20_000, 'partnerPayable' => 20_005, 'taxIncluded' => 0],
    ]]);
    $b = ProposalCalculator::calculatePackage($pkg, moneyProposalVersion());
    expect($b['expectedRevenue'])->toBe(-5)
        ->and($b['marginBp'])->toBe(-2);
});

it('keeps advance + balance = total and excludes complimentary values (property)', function () {
    mt_srand(42);
    for ($run = 0; $run < 100; $run++) {
        $lines = [];
        for ($i = 0, $n = mt_rand(1, 5); $i < $n; $i++) {
            $lines[] = ['id' => "L{$i}", 'serviceRequestId' => "s{$i}", 'quotationId' => "q{$i}", 'quotationVersion' => 1, 'title' => 't', 'customerAmount' => mt_rand(0, 9_000_000), 'partnerPayable' => mt_rand(0, 8_000_000), 'taxIncluded' => 0];
        }
        $pkg = moneyPackage([
            'lines' => $lines,
            'discount' => ['label' => 'd', 'type' => mt_rand(0, 1) ? 'flat' : 'percent', 'value' => mt_rand(0, 3_000_000)],
            'complimentary' => [['id' => 'c', 'title' => 'c', 'indicativeValue' => mt_rand(1, 5_000_000)]],
            'optional' => [['id' => 'L0:x', 'title' => 'x', 'price' => mt_rand(1, 500_000), 'taxBp' => mt_rand(0, 5000)]],
        ]);
        $version = moneyProposalVersion([
            'taxes' => mt_rand(0, 1) ? [['label' => 'GST', 'basisPoints' => mt_rand(0, 5000)]] : [],
            'advance' => mt_rand(0, 1) ? ['basisPoints' => mt_rand(0, 10000), 'dueDays' => 1] : ['fixedAmount' => mt_rand(0, 9_000_000), 'dueDays' => 1],
        ]);
        $b = ProposalCalculator::calculatePackage($pkg, $version, null, ['L0:x']);
        $without = ProposalCalculator::calculatePackage([...$pkg, 'complimentary' => []], $version, null, ['L0:x']);
        expect($b['advance'] + $b['balance'])->toBe($b['total'])
            ->and($b['total'])->toBe($without['total'])
            ->and(array_sum(array_column($b['lines'], 'payable')) + $b['selectedOptional'])->toBe($b['total']);
    }
});

it('needs approval above the threshold, always at 0', function () {
    $v = moneyProposalVersion();
    expect(ProposalCalculator::needsApproval($v, 0))->toBeTrue()
        ->and(ProposalCalculator::needsApproval($v, 1_511_999))->toBeTrue()
        ->and(ProposalCalculator::needsApproval($v, 1_512_000))->toBeFalse();
});

it('validates proposals with the console messages', function () {
    $ok = [
        'qA' => ['status' => 'approved', 'approvedVersion' => 1, 'validUntil' => '2027-02-01', 'serviceRequestCancelled' => false],
        'qB' => ['status' => 'approved', 'approvedVersion' => 2, 'validUntil' => '2027-02-01', 'serviceRequestCancelled' => false],
    ];
    expect(ProposalCalculator::validate(moneyProposalVersion(), new ProposalValidationContext('2026-12-17', $ok)))->toBe([]);

    $bad = moneyProposalVersion(['title' => ' ', 'validUntil' => '2026-12-16', 'packages' => [
        moneyPackage(['name' => 'Gold', 'discount' => ['label' => 'x', 'type' => 'percent', 'value' => 10001], 'lines' => [
            ['id' => 'A', 'serviceRequestId' => 'srA', 'quotationId' => 'qA', 'quotationVersion' => 1, 'title' => 'Catering', 'customerAmount' => 0, 'partnerPayable' => 0, 'taxIncluded' => 0],
            ['id' => 'A2', 'serviceRequestId' => 'srA', 'quotationId' => 'qX', 'quotationVersion' => 1, 'title' => 'Catering again', 'customerAmount' => 5, 'partnerPayable' => 0, 'taxIncluded' => 0],
        ]]),
        moneyPackage(['name' => 'Empty', 'lines' => []]),
    ]]);
    $ctx = new ProposalValidationContext('2026-12-17', [
        'qA' => ['status' => 'under_review', 'approvedVersion' => null, 'validUntil' => '2026-12-01', 'serviceRequestCancelled' => true],
    ]);
    expect(ProposalCalculator::validate($bad, $ctx))->toBe([
        'Proposal title is required.',
        'Proposal validity must be today or later.',
        'Gold: quotation for Catering is not approved (under_review).',
        'Gold: Catering uses version 1, approved is none.',
        'Gold: quotation for Catering expired on 2026-12-01.',
        'Gold: service Catering was cancelled.',
        'Gold: Catering needs a customer price.',
        'Gold: a service appears twice (Catering again).',
        'Gold: quotation for Catering again not found.',
        'Gold: discount must be 0–100%.',
        'Empty: add at least one service.',
    ]);
    expect(ProposalCalculator::validate(moneyProposalVersion(['packages' => []]), new ProposalValidationContext('2026-12-17', [])))
        ->toBe(['Add at least one package.']);
});

it('runs the full (mock) validation and de-duplicates', function () {
    $ctx = new ProposalValidationContext('2026-12-17', [
        'qA' => ['status' => 'approved', 'approvedVersion' => 1, 'validUntil' => '2027-02-01', 'serviceRequestCancelled' => false, 'reference' => 'QUO-2026-0001',
            'versionValidUntil' => [1 => '2027-01-10'], 'activePricing' => ['quotationVersion' => 1, 'customerPrice' => 1_130_000], 'pendingOverride' => true],
        'qB' => ['status' => 'approved', 'approvedVersion' => 2, 'validUntil' => '2027-02-01', 'serviceRequestCancelled' => false, 'reference' => 'QUO-2026-0002',
            'versionValidUntil' => [2 => '2027-02-01'], 'activePricing' => ['quotationVersion' => 2, 'customerPrice' => 560_000], 'pendingOverride' => false],
    ]);
    $v = moneyProposalVersion(['packages' => [
        moneyPackage(['optional' => [['id' => 'A:o1', 'title' => 'Dessert bar', 'price' => 1, 'taxBp' => 0], ['id' => 'Z:o2', 'title' => 'Fireworks', 'price' => 1, 'taxBp' => 0]]]),
        moneyPackage(['id' => 'pk2', 'name' => 'Premium', 'optional' => []]),
    ]]);
    expect(ProposalCalculator::fullValidate($v, $ctx))->toBe([
        'Premium: optional extra “Fireworks” is not linked to a service in this package.',
        'Premium: proposal validity (2027-01-15) is after the quotation validity for Catering — Malabar (2027-01-10).',
        'Premium: Catering — Malabar price differs from the approved customer price (₹11,300). Change prices on the quotation.',
        'Premium: a price override on QUO-2026-0001 is waiting for approval.',
    ]);
});
