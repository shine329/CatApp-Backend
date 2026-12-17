<?php

declare(strict_types=1);

namespace App\Shared\Money;

use DivisionByZeroError;
use InvalidArgumentException;

/**
 * Integer money helpers, port of the console `core/domain/money.ts` (M2 spec
 * § 3.1). Amounts are integer paise, rates integer basis points; rounding is
 * half-up (away from zero). No floats except when parsing a quantity.
 *
 * Products that could overflow a 64-bit integer (very large amounts × large
 * weights in `allocate`) are computed with bcmath instead, so results stay exact.
 */
final class Money
{
    /** Integer division rounded half away from zero. */
    public static function divRoundHalfUp(int $n, int $d): int
    {
        if ($d === 0) {
            throw new DivisionByZeroError('Division by zero');
        }
        $sign = ($n <=> 0) * ($d <=> 0);
        $an = abs($n);
        $ad = abs($d);
        $q = intdiv($an, $ad);
        $r = $an - $q * $ad;

        return $sign * ($r * 2 >= $ad ? $q + 1 : $q);
    }

    /** Floor division (towards −∞) for any signs. */
    public static function floorDiv(int $n, int $d): int
    {
        if ($d === 0) {
            throw new DivisionByZeroError('Division by zero');
        }
        $q = intdiv($n, $d);
        if (($n % $d !== 0) && (($n < 0) !== ($d < 0))) {
            $q--;
        }

        return $q;
    }

    /** amount × bp / 10000, rounded half-up to the paisa. */
    public static function percentOf(int $amount, int $bp): int
    {
        return self::mulDivHalfUp($amount, $bp, 10000);
    }

    /**
     * quantity × unit price. The quantity (≤ 2 decimals) is scaled to
     * hundredths first so the multiplication stays exact.
     */
    public static function lineAmount(float|int|string $quantity, int $unitPrice): int
    {
        if (is_string($quantity) && ! is_numeric($quantity)) {
            throw new InvalidArgumentException('Quantity must be numeric.');
        }
        $hundredths = (int) round(((float) $quantity) * 100);

        return self::mulDivHalfUp($hundredths, $unitPrice, 100);
    }

    /** @param iterable<int> $values */
    public static function sum(iterable $values): int
    {
        $s = 0;
        foreach ($values as $v) {
            $s += $v;
        }

        return $s;
    }

    /**
     * Splits `total` across `weights` proportionally so the parts add up
     * exactly to `total` (largest remainder; ties go to the lower index).
     * Integer form of the console version, with no precision loss. Weights and
     * total are non-negative in every caller.
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    public static function allocate(int $total, array $weights): array
    {
        $sum = self::sum($weights);
        if ($sum === 0 || $weights === []) {
            return array_map(fn (): int => 0, $weights);
        }
        if ($total < 0 || $sum < 0) {
            throw new InvalidArgumentException('allocate() takes a non-negative total and weights.');
        }

        $floors = [];
        $fracs = [];
        foreach ($weights as $i => $w) {
            if ($w < 0) {
                throw new InvalidArgumentException('allocate() takes non-negative weights.');
            }
            [$q, $r] = self::mulDivRem($total, $w, $sum);
            $floors[] = $q;
            $fracs[$i] = $r;
        }
        $remainder = $total - self::sum($floors);

        // The first `remainder` indices by fraction desc, then index asc, get one more.
        $order = array_keys($weights);
        usort($order, fn (int $a, int $b): int => [$fracs[$b], $a] <=> [$fracs[$a], $b]);
        $bonus = array_flip(array_slice($order, 0, max(0, $remainder)));

        return array_map(
            fn (int $i, int $floor): int => isset($bonus[$i]) ? $floor + 1 : $floor,
            array_keys($floors),
            $floors,
        );
    }

    /**
     * `₹` with Indian digit grouping; no decimals when the amount is whole
     * rupees, otherwise 2 decimals (console `formatMoney`). E.g. `₹1,13,97,000`,
     * `₹123.45`, `-₹500`.
     */
    public static function formatInr(int $minor): string
    {
        $negative = $minor < 0;
        $abs = abs($minor);
        $rupees = intdiv($abs, 100);
        $paise = $abs % 100;

        $digits = (string) $rupees;
        if (strlen($digits) > 3) {
            $last3 = substr($digits, -3);
            $rest = substr($digits, 0, -3);
            $rest = (string) preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $digits = $rest.','.$last3;
        }
        $out = '₹'.$digits.($paise !== 0 ? '.'.str_pad((string) $paise, 2, '0', STR_PAD_LEFT) : '');

        return $negative ? '-'.$out : $out;
    }

    /** Basis points as a percentage: `18%`, `12.5%`, `2.25%` (console `formatPercent`). */
    public static function formatPercent(int $bp): string
    {
        $decimals = $bp % 100 === 0 ? 0 : ($bp % 10 === 0 ? 1 : 2);

        return number_format($bp / 100, $decimals, '.', '').'%';
    }

    /** a × b / d (d > 0) rounded half away from zero, exact for any int inputs. */
    private static function mulDivHalfUp(int $a, int $b, int $d): int
    {
        [$q, $r] = self::mulDivRem(abs($a), abs($b), $d);
        $sign = ($a <=> 0) * ($b <=> 0);

        return $sign * ($r * 2 >= $d ? $q + 1 : $q);
    }

    /**
     * floor(a × b / d) and the remainder, for non-negative a, b and positive d,
     * exact even when a × b exceeds 64 bits.
     *
     * @return array{0: int, 1: int}
     */
    private static function mulDivRem(int $a, int $b, int $d): array
    {
        if ($a === 0 || $b === 0) {
            return [0, 0];
        }
        if ($a <= intdiv(PHP_INT_MAX, $b)) {
            $p = $a * $b;

            return [intdiv($p, $d), $p % $d];
        }
        $p = bcmul((string) $a, (string) $b, 0);

        return [(int) bcdiv($p, (string) $d, 0), (int) bcmod($p, (string) $d, 0)];
    }
}
