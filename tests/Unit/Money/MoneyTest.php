<?php

declare(strict_types=1);

use App\Shared\Money\Money;

/*
 * Golden tests from the console `money.spec.ts` (M2 spec § 3.5) plus
 * property checks for `allocate` (§ 10).
 */

it('rounds percentages half-up to the paisa', function () {
    expect(Money::percentOf(10_000, 1800))->toBe(1800)
        ->and(Money::percentOf(333, 1800))->toBe(60)
        ->and(Money::percentOf(25, 5000))->toBe(13)
        ->and(Money::percentOf(-25, 5000))->toBe(-13)
        ->and(Money::percentOf(0, 1800))->toBe(0);
});

it('divides with half-up rounding away from zero', function () {
    expect(Money::divRoundHalfUp(5, 2))->toBe(3)
        ->and(Money::divRoundHalfUp(-5, 2))->toBe(-3)
        ->and(Money::divRoundHalfUp(4, 3))->toBe(1)
        ->and(Money::divRoundHalfUp(5, -2))->toBe(-3);
    expect(fn () => Money::divRoundHalfUp(1, 0))->toThrow(DivisionByZeroError::class);
});

it('floor-divides like Math.floor for every sign', function () {
    expect(Money::floorDiv(7, 2))->toBe(3)
        ->and(Money::floorDiv(-7, 2))->toBe(-4)
        ->and(Money::floorDiv(7, -2))->toBe(-4)
        ->and(Money::floorDiv(-8, 2))->toBe(-4);
});

it('multiplies plain quantities exactly', function () {
    expect(Money::lineAmount(250, 45_000))->toBe(11_250_000)
        ->and(Money::lineAmount(2.5, 120_000))->toBe(300_000)
        ->and(Money::lineAmount(0.1, 3))->toBe(0)
        ->and(Money::lineAmount(0.3, 5))->toBe(2)
        ->and(Money::lineAmount('2.5', 120_000))->toBe(300_000);
});

it('allocates a total exactly across weights', function () {
    expect(Money::allocate(100, [1, 1, 1]))->toBe([34, 33, 33])
        ->and(Money::allocate(50, [0, 0]))->toBe([0, 0])
        ->and(Money::allocate(10, []))->toBe([])
        ->and(Money::allocate(1_000_000, [9_000_000, 1_350_000]))->toBe([869_565, 130_435]);
});

it('always allocates the whole total (property)', function () {
    mt_srand(20261217);
    for ($run = 0; $run < 300; $run++) {
        $weights = [];
        for ($i = 0, $n = mt_rand(1, 8); $i < $n; $i++) {
            $weights[] = mt_rand(0, 3) === 0 ? 0 : mt_rand(1, 50_000_000);
        }
        $total = mt_rand(0, 20_000_000);
        $parts = Money::allocate($total, $weights);
        expect(array_sum($parts))->toBe(array_sum($weights) === 0 ? 0 : $total);
        foreach ($parts as $i => $p) {
            expect($p)->toBeGreaterThanOrEqual(0);
            if ($weights[$i] === 0) {
                expect($p)->toBe(0);
            }
        }
    }
});

it('stays exact when products exceed 64 bits', function () {
    // ₹50 crore spread over two ₹25 crore lines: total × weight ≈ 1.25e20.
    $parts = Money::allocate(5_000_000_000, [2_500_000_000, 2_500_000_001]);
    expect(array_sum($parts))->toBe(5_000_000_000)
        ->and($parts)->toBe([2_500_000_000, 2_500_000_000]);
    expect(Money::percentOf(PHP_INT_MAX >> 10, 10000))->toBe(PHP_INT_MAX >> 10);
});

it('formats INR with Indian digit grouping and percentages', function () {
    expect(Money::formatInr(1_25_00_000_00))->toContain('1,25,00,000')
        ->and(Money::formatInr(1_25_00_000_00))->toBe('₹1,25,00,000')
        ->and(Money::formatInr(12_345))->toContain('123.45')
        ->and(Money::formatInr(11_397_000))->toBe('₹1,13,970')
        ->and(Money::formatInr(1_139_700_000))->toBe('₹1,13,97,000')
        ->and(Money::formatInr(99_900))->toBe('₹999')
        ->and(Money::formatInr(100_005))->toBe('₹1,000.05')
        ->and(Money::formatInr(-50_000))->toBe('-₹500')
        ->and(Money::formatInr(0))->toBe('₹0');
    expect(Money::formatPercent(1250))->toBe('12.5%')
        ->and(Money::formatPercent(1800))->toBe('18%')
        ->and(Money::formatPercent(225))->toBe('2.25%');
});
