<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

/** Port of the console `formatMoneyCompact` and `budgetLabel` (decision 12). Amounts are paise. */
final class MoneyFormat
{
    /** ₹1.2L / ₹45K / ₹3.4Cr. */
    public static function compact(int $minor): string
    {
        $r = $minor / 100;
        $a = abs($r);
        $sign = $r < 0 ? '-' : '';
        if ($a >= 1e7) {
            return $sign.'₹'.self::trim($a / 1e7).'Cr';
        }
        if ($a >= 1e5) {
            return $sign.'₹'.self::trim($a / 1e5).'L';
        }
        if ($a >= 1e3) {
            return $sign.'₹'.self::trim($a / 1e3).'K';
        }

        return $sign.'₹'.(int) round($a);
    }

    /** Console `budgetLabel` (views.ts): zero amounts count as "not set", like JavaScript. */
    public static function budgetLabel(BudgetMode $mode, ?int $amount, ?int $min, ?int $max): string
    {
        if ($mode === BudgetMode::Amount && $amount !== null && $amount !== 0) {
            return self::compact($amount);
        }
        if ($mode === BudgetMode::Range && $min !== null && $min !== 0 && $max !== null && $max !== 0) {
            return self::compact($min).'–'.self::compact($max);
        }

        return 'Not decided';
    }

    private static function trim(float $n): string
    {
        $s = number_format($n, 1, '.', '');

        return str_ends_with($s, '.0') ? substr($s, 0, -2) : $s;
    }
}
