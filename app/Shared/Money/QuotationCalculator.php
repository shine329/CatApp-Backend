<?php

declare(strict_types=1);

namespace App\Shared\Money;

/**
 * Port of the console `quotation-calculator.ts` (M2 spec § 3.2). Pure
 * functions over a `QuotationContent` array (camelCase keys, as stored in
 * jsonb). The server's figures are authoritative.
 *
 * Pricing rules:
 *   line base       = quantity × unit price (half-up to the paisa)
 *   line discount   = min(base × discountBp, base)
 *   quotation disc. = flat or % of Σ(after line discount), clamped, spread
 *                     over lines (largest remainder) before tax
 *   line tax        = (base − line discount − share) × taxBp
 *   charges         = amount + amount × taxBp (per charge)
 *   optional extras = only when selected: price + price × taxBp
 *   complimentary   = never in totals
 *   advance         = fixed amount, or % of total; clamped to [0, total]
 *
 * @phpstan-type LineBreakdown array{id: string, base: int, lineDiscount: int, quotationDiscountShare: int, taxable: int, tax: int, total: int}
 * @phpstan-type QuotationBreakdown array{lines: list<LineBreakdown>, itemsBase: int, lineDiscounts: int, quotationDiscount: int, itemsNet: int, charges: int, chargesTax: int, itemsTax: int, selectedExtras: list<array<string, mixed>>, extrasAmount: int, extrasTax: int, taxTotal: int, total: int, baseTotal: int, advance: int, balance: int, complimentaryValue: int, discountTotal: int}
 */
final class QuotationCalculator
{
    /**
     * @param  array<string, mixed>  $content  `QuotationContent`
     * @param  iterable<string>  $selectedOptionalIds
     * @return QuotationBreakdown
     */
    public static function calculate(array $content, iterable $selectedOptionalIds = []): array
    {
        $items = self::list($content['items'] ?? []);
        $charges = self::list($content['charges'] ?? []);
        $optional = self::list($content['optional'] ?? []);
        $complimentary = self::list($content['complimentary'] ?? []);

        $bases = [];
        $lineDiscounts = [];
        $afterLine = [];
        foreach ($items as $item) {
            $base = Money::lineAmount(self::quantity($item['quantity'] ?? 0), self::int($item['unitPrice'] ?? 0));
            $discount = min(Money::percentOf($base, self::int($item['discountBp'] ?? 0)), $base);
            $bases[] = $base;
            $lineDiscounts[] = $discount;
            $afterLine[] = $base - $discount;
        }
        $afterLineTotal = Money::sum($afterLine);

        $quotationDiscount = 0;
        $discount = is_array($content['discount'] ?? null) ? $content['discount'] : null;
        if ($discount !== null && self::int($discount['value'] ?? 0) > 0) {
            $value = self::int($discount['value']);
            $quotationDiscount = ($discount['type'] ?? null) === 'flat' ? $value : Money::percentOf($afterLineTotal, $value);
            $quotationDiscount = min(max($quotationDiscount, 0), $afterLineTotal);
        }
        $shares = Money::allocate($quotationDiscount, $afterLine);

        $lines = [];
        foreach ($items as $i => $item) {
            $taxable = $afterLine[$i] - $shares[$i];
            $tax = Money::percentOf($taxable, self::int($item['taxBp'] ?? 0));
            $lines[] = [
                'id' => (string) ($item['id'] ?? ''),
                'base' => $bases[$i],
                'lineDiscount' => $lineDiscounts[$i],
                'quotationDiscountShare' => $shares[$i],
                'taxable' => $taxable,
                'tax' => $tax,
                'total' => $taxable + $tax,
            ];
        }

        $chargesAmount = 0;
        $chargesTax = 0;
        foreach ($charges as $c) {
            $amount = self::int($c['amount'] ?? 0);
            $chargesAmount += $amount;
            $chargesTax += Money::percentOf($amount, self::int($c['taxBp'] ?? 0));
        }

        $ids = [];
        foreach ($selectedOptionalIds as $id) {
            $ids[(string) $id] = true;
        }
        $selected = [];
        $extrasAmount = 0;
        $extrasTax = 0;
        foreach ($optional as $o) {
            if (! isset($ids[(string) ($o['id'] ?? '')])) {
                continue;
            }
            $price = self::int($o['price'] ?? 0);
            $selected[] = $o;
            $extrasAmount += $price;
            $extrasTax += Money::percentOf($price, self::int($o['taxBp'] ?? 0));
        }

        $itemsNet = Money::sum(array_column($lines, 'taxable'));
        $itemsTax = Money::sum(array_column($lines, 'tax'));
        $baseTotal = $itemsNet + $itemsTax + $chargesAmount + $chargesTax;
        $total = $baseTotal + $extrasAmount + $extrasTax;

        $advance = self::advance(is_array($content['advance'] ?? null) ? $content['advance'] : [], $total);

        $complimentaryValue = 0;
        foreach ($complimentary as $c) {
            $complimentaryValue += self::int($c['indicativeValue'] ?? 0);
        }

        return [
            'lines' => $lines,
            'itemsBase' => Money::sum($bases),
            'lineDiscounts' => Money::sum($lineDiscounts),
            'quotationDiscount' => $quotationDiscount,
            'itemsNet' => $itemsNet,
            'charges' => $chargesAmount,
            'chargesTax' => $chargesTax,
            'itemsTax' => $itemsTax,
            'selectedExtras' => $selected,
            'extrasAmount' => $extrasAmount,
            'extrasTax' => $extrasTax,
            'taxTotal' => $itemsTax + $chargesTax + $extrasTax,
            'total' => $total,
            'baseTotal' => $baseTotal,
            'advance' => $advance,
            'balance' => $total - $advance,
            'complimentaryValue' => $complimentaryValue,
            'discountTotal' => Money::sum($lineDiscounts) + $quotationDiscount,
        ];
    }

    /**
     * Submission checks (console `validateQuotationContent` plus the backend
     * additions in spec § 3.2). Exact messages, in order; empty = valid.
     *
     * @param  array<string, mixed>  $content
     * @param  string  $today  IST `yyyy-MM-dd`
     * @return list<string>
     */
    public static function validate(array $content, string $today): array
    {
        $errors = [];
        if (trim(self::str($content['packageName'] ?? '')) === '') {
            $errors[] = 'Package name is required.';
        }
        $items = self::list($content['items'] ?? []);
        if ($items === []) {
            $errors[] = 'Add at least one priced item.';
        }
        foreach ($items as $idx => $i) {
            $n = $idx + 1;
            if (trim(self::str($i['name'] ?? '')) === '') {
                $errors[] = "Item {$n}: name is required.";
            }
            $q = $i['quantity'] ?? null;
            if (! is_numeric($q) || (float) $q <= 0) {
                $errors[] = "Item {$n}: quantity must be greater than zero.";
            }
            $price = $i['unitPrice'] ?? null;
            if (! is_int($price) || $price < 0) {
                $errors[] = "Item {$n}: unit price is invalid.";
            }
            $disc = $i['discountBp'] ?? 0;
            if (! is_int($disc) || $disc < 0 || $disc > 10000) {
                $errors[] = "Item {$n}: discount must be 0–100%.";
            }
            $tax = $i['taxBp'] ?? 0;
            if (! is_int($tax) || $tax < 0 || $tax > 5000) {
                $errors[] = "Item {$n}: tax rate must be 0–50%.";
            }
        }
        foreach (self::list($content['charges'] ?? []) as $idx => $c) {
            $n = $idx + 1;
            if (self::int($c['amount'] ?? 0) < 0) {
                $errors[] = "Charge {$n}: amount cannot be negative.";
            }
            $tax = $c['taxBp'] ?? 0;
            if (! is_int($tax) || $tax < 0 || $tax > 5000) {
                $errors[] = "Charge {$n}: tax rate must be 0–50%.";
            }
        }
        foreach (self::list($content['optional'] ?? []) as $idx => $o) {
            $n = $idx + 1;
            if (trim(self::str($o['title'] ?? '')) === '') {
                $errors[] = "Optional extra {$n}: title is required.";
            }
            if (self::int($o['price'] ?? 0) <= 0) {
                $errors[] = "Optional extra {$n}: price must be greater than zero.";
            }
            $tax = $o['taxBp'] ?? 0;
            if (! is_int($tax) || $tax < 0 || $tax > 5000) {
                $errors[] = "Optional extra {$n}: tax rate must be 0–50%.";
            }
        }
        foreach (self::list($content['complimentary'] ?? []) as $idx => $c) {
            if (trim(self::str($c['title'] ?? '')) === '') {
                $errors[] = 'Complimentary extra '.($idx + 1).': title is required.';
            }
        }
        $validUntil = self::str($content['validUntil'] ?? '');
        if ($validUntil === '' || $validUntil < $today) {
            $errors[] = 'Validity date must be today or later.';
        }
        if (($content['availabilityConfirmed'] ?? false) !== true) {
            $errors[] = 'Confirm your availability for the event date.';
        }
        $advance = is_array($content['advance'] ?? null) ? $content['advance'] : [];
        $bp = $advance['basisPoints'] ?? null;
        if ($bp !== null && (! is_int($bp) || $bp < 0 || $bp > 10000)) {
            $errors[] = 'Advance must be 0–100%.';
        }
        $fixed = $advance['fixedAmount'] ?? null;
        if ($fixed !== null && (! is_int($fixed) || $fixed < 0)) {
            $errors[] = 'Advance amount cannot be negative.';
        }
        $discount = is_array($content['discount'] ?? null) ? $content['discount'] : null;
        if ($discount !== null && ($discount['type'] ?? null) === 'percent' && self::int($discount['value'] ?? 0) > 10000) {
            $errors[] = 'Quotation discount must be 0–100%.';
        }

        return $errors;
    }

    /**
     * Advance (fixed amount, else % of total), clamped to [0, total]. Shared
     * with the proposal calculator.
     *
     * @param  array<array-key, mixed>  $advance  `{basisPoints?, fixedAmount?, dueDays}`
     */
    public static function advance(array $advance, int $total): int
    {
        $fixed = $advance['fixedAmount'] ?? null;
        $amount = $fixed !== null
            ? self::int($fixed)
            : Money::percentOf($total, self::int($advance['basisPoints'] ?? 0));

        return min(max($amount, 0), $total);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function list(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $out[] = $row;
            }
        }

        return $out;
    }

    private static function int(mixed $v): int
    {
        return is_int($v) ? $v : (is_numeric($v) ? (int) $v : 0);
    }

    private static function quantity(mixed $v): float|int
    {
        return is_int($v) || is_float($v) ? $v : (is_numeric($v) ? (float) $v : 0);
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : (is_scalar($v) ? (string) $v : '');
    }
}
