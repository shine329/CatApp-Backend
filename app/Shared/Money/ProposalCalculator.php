<?php

declare(strict_types=1);

namespace App\Shared\Money;

/**
 * Port of the console `proposal-calculator.ts` (M2 spec § 3.4) plus the
 * mock's `fullValidation`, `needsApproval` and booking-creation figures
 * (`acceptedLines`). Pure functions over `ProposalPackage` / `ProposalVersion`
 * arrays (camelCase keys, as stored in jsonb).
 *
 * Package rules:
 *  - the package discount applies only when every line is accepted;
 *  - proposal taxes apply to the discounted subtotal of the selected lines;
 *  - optional extras add only when selected (price + tax);
 *  - complimentary extras never change the total.
 *
 * @phpstan-type ProposalLineTotal array{lineId: string, customerAmount: int, discountShare: int, taxShare: int, payable: int, partnerPayable: int}
 * @phpstan-type PackageBreakdown array{lines: list<ProposalLineTotal>, isFullAcceptance: bool, subtotal: int, discount: int, extraTax: int, selectedOptional: int, total: int, advance: int, balance: int, taxIncluded: int, complimentaryValue: int, partnerPayable: int, expectedRevenue: int, marginBp: int}
 * @phpstan-type AcceptedLineFigures array{lineId: string, linePayable: int, optionalIds: list<string>, extrasAmount: int, agreedAmount: int, partnerPayable: int, commission: int, advanceAmount: int}
 */
final class ProposalCalculator
{
    /**
     * @param  array<string, mixed>  $pkg  `ProposalPackage`
     * @param  array<string, mixed>  $version  `ProposalVersion` (only `taxes` and `advance` are read)
     * @param  iterable<string>|null  $selectedLineIds  null = every line
     * @param  iterable<string>  $selectedOptionalIds
     * @return PackageBreakdown
     */
    public static function calculatePackage(array $pkg, array $version, ?iterable $selectedLineIds = null, iterable $selectedOptionalIds = []): array
    {
        $all = self::list($pkg['lines'] ?? []);
        $ids = [];
        if ($selectedLineIds === null) {
            foreach ($all as $l) {
                $ids[self::str($l['id'] ?? '')] = true;
            }
        } else {
            foreach ($selectedLineIds as $id) {
                $ids[(string) $id] = true;
            }
        }
        $selected = array_values(array_filter($all, fn (array $l): bool => isset($ids[self::str($l['id'] ?? '')])));
        $full = count($selected) === count($all) && $all !== [];
        $amounts = array_map(fn (array $l): int => self::int($l['customerAmount'] ?? 0), $selected);
        $subtotal = Money::sum($amounts);

        $discount = 0;
        $d = is_array($pkg['discount'] ?? null) ? $pkg['discount'] : null;
        if ($full && $d !== null && self::int($d['value'] ?? 0) > 0) {
            $value = self::int($d['value']);
            $discount = ($d['type'] ?? null) === 'flat' ? $value : Money::percentOf($subtotal, $value);
            $discount = min(max($discount, 0), $subtotal);
        }
        $discountShares = Money::allocate($discount, $amounts);
        $taxable = $subtotal - $discount;

        $extraTax = 0;
        foreach (self::list($version['taxes'] ?? []) as $t) {
            $extraTax += Money::percentOf($taxable, self::int($t['basisPoints'] ?? 0));
        }
        $taxShares = Money::allocate($extraTax, array_map(fn (int $a, int $s): int => $a - $s, $amounts, $discountShares));

        $optIds = [];
        foreach ($selectedOptionalIds as $id) {
            $optIds[(string) $id] = true;
        }
        $selectedOptional = 0;
        foreach (self::list($pkg['optional'] ?? []) as $o) {
            if (isset($optIds[self::str($o['id'] ?? '')])) {
                $price = self::int($o['price'] ?? 0);
                $selectedOptional += $price + Money::percentOf($price, self::int($o['taxBp'] ?? 0));
            }
        }

        $lines = [];
        $partnerPayable = 0;
        $taxIncluded = 0;
        foreach ($selected as $i => $l) {
            $pp = self::int($l['partnerPayable'] ?? 0);
            $partnerPayable += $pp;
            $taxIncluded += self::int($l['taxIncluded'] ?? 0);
            $lines[] = [
                'lineId' => self::str($l['id'] ?? ''),
                'customerAmount' => $amounts[$i],
                'discountShare' => $discountShares[$i],
                'taxShare' => $taxShares[$i],
                'payable' => $amounts[$i] - $discountShares[$i] + $taxShares[$i],
                'partnerPayable' => $pp,
            ];
        }

        $total = $taxable + $extraTax + $selectedOptional;
        $advance = QuotationCalculator::advance(is_array($version['advance'] ?? null) ? $version['advance'] : [], $total);
        $expectedRevenue = $total - $selectedOptional - $extraTax - $partnerPayable;

        $complimentaryValue = 0;
        foreach (self::list($pkg['complimentary'] ?? []) as $c) {
            $complimentaryValue += self::int($c['indicativeValue'] ?? 0);
        }

        return [
            'lines' => $lines,
            'isFullAcceptance' => $full,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'extraTax' => $extraTax,
            'selectedOptional' => $selectedOptional,
            'total' => $total,
            'advance' => $advance,
            'balance' => $total - $advance,
            'taxIncluded' => $taxIncluded,
            'complimentaryValue' => $complimentaryValue,
            'partnerPayable' => $partnerPayable,
            'expectedRevenue' => $expectedRevenue,
            // Exact port of JS Math.round(r × 10000 / total): floor(x + ½).
            'marginBp' => $total > 0 ? Money::floorDiv(2 * $expectedRevenue * 10000 + $total, 2 * $total) : 0,
        ];
    }

    /**
     * Figures of the `accepted_lines` rows an acceptance writes, one per
     * selected line in package order (mock booking creation, spec § 1.3/§ 3.4):
     *   extras      = Σ(price + tax) of selected optional extras keyed `"{lineId}:…"`
     *   agreed      = line payable + extras
     *   partner     = line partnerPayable + extras
     *   commission  = agreed − partner
     *   advance     = fixed version advance → allocate(breakdown advance, line payables);
     *                 else percentOf(agreed, basisPoints ?? 0) per line.
     *
     * @param  array<string, mixed>  $pkg
     * @param  array<string, mixed>  $version
     * @param  iterable<string>|null  $selectedLineIds  null = every line
     * @param  iterable<string>  $selectedOptionalIds
     * @return list<AcceptedLineFigures>
     */
    public static function acceptedLines(array $pkg, array $version, ?iterable $selectedLineIds = null, iterable $selectedOptionalIds = []): array
    {
        $optIds = [];
        foreach ($selectedOptionalIds as $id) {
            $optIds[] = (string) $id;
        }
        $breakdown = self::calculatePackage($pkg, $version, $selectedLineIds, $optIds);

        $optional = [];
        foreach (self::list($pkg['optional'] ?? []) as $o) {
            $optional[self::str($o['id'] ?? '')] = $o;
        }

        $advanceSpec = is_array($version['advance'] ?? null) ? $version['advance'] : [];
        $fixed = ($advanceSpec['fixedAmount'] ?? null) !== null;
        $fixedShares = $fixed ? Money::allocate($breakdown['advance'], array_column($breakdown['lines'], 'payable')) : [];

        $out = [];
        foreach ($breakdown['lines'] as $i => $line) {
            $mine = [];
            $extras = 0;
            foreach ($optIds as $id) {
                if (isset($optional[$id]) && str_starts_with($id, $line['lineId'].':')) {
                    $mine[] = $id;
                    $price = self::int($optional[$id]['price'] ?? 0);
                    $extras += $price + Money::percentOf($price, self::int($optional[$id]['taxBp'] ?? 0));
                }
            }
            $agreed = $line['payable'] + $extras;
            $partner = $line['partnerPayable'] + $extras;
            $out[] = [
                'lineId' => $line['lineId'],
                'linePayable' => $line['payable'],
                'optionalIds' => $mine,
                'extrasAmount' => $extras,
                'agreedAmount' => $agreed,
                'partnerPayable' => $partner,
                'commission' => $agreed - $partner,
                'advanceAmount' => $fixed ? $fixedShares[$i] : Money::percentOf($agreed, self::int($advanceSpec['basisPoints'] ?? 0)),
            ];
        }

        return $out;
    }

    /**
     * Console `validateProposal`: checks before approval/publication. Empty = publishable.
     *
     * @param  array<string, mixed>  $version
     * @return list<string>
     */
    public static function validate(array $version, ProposalValidationContext $ctx): array
    {
        $errors = [];
        if (trim(self::str($version['title'] ?? '')) === '') {
            $errors[] = 'Proposal title is required.';
        }
        $packages = self::list($version['packages'] ?? []);
        if ($packages === []) {
            $errors[] = 'Add at least one package.';
        }
        $validUntil = self::str($version['validUntil'] ?? '');
        if ($validUntil === '' || $validUntil < $ctx->today) {
            $errors[] = 'Proposal validity must be today or later.';
        }
        foreach ($packages as $p) {
            $name = self::str($p['name'] ?? '');
            $lines = self::list($p['lines'] ?? []);
            if ($lines === []) {
                $errors[] = "{$name}: add at least one service.";
            }
            $seen = [];
            foreach ($lines as $l) {
                $title = self::str($l['title'] ?? '');
                $srId = self::str($l['serviceRequestId'] ?? '');
                if (isset($seen[$srId])) {
                    $errors[] = "{$name}: a service appears twice ({$title}).";
                }
                $seen[$srId] = true;
                $q = $ctx->quotations[self::str($l['quotationId'] ?? '')] ?? null;
                if ($q === null) {
                    $errors[] = "{$name}: quotation for {$title} not found.";

                    continue;
                }
                if ($q['status'] !== 'approved') {
                    $errors[] = "{$name}: quotation for {$title} is not approved ({$q['status']}).";
                }
                $approved = $q['approvedVersion'] ?? null;
                $lineVersion = $l['quotationVersion'] ?? null;
                if ($approved !== $lineVersion) {
                    $errors[] = "{$name}: {$title} uses version ".self::str($lineVersion).', approved is '.($approved ?? 'none').'.';
                }
                $qValid = $q['validUntil'] ?? null;
                if ($qValid !== null && $qValid !== '' && $qValid < $ctx->today) {
                    $errors[] = "{$name}: quotation for {$title} expired on {$qValid}.";
                }
                if ($q['serviceRequestCancelled'] ?? false) {
                    $errors[] = "{$name}: service {$title} was cancelled.";
                }
                if (self::int($l['customerAmount'] ?? 0) <= 0) {
                    $errors[] = "{$name}: {$title} needs a customer price.";
                }
            }
            $d = is_array($p['discount'] ?? null) ? $p['discount'] : null;
            if ($d !== null && ($d['type'] ?? null) === 'percent') {
                $v = self::int($d['value'] ?? 0);
                if ($v < 0 || $v > 10000) {
                    $errors[] = "{$name}: discount must be 0–100%.";
                }
            }
        }

        return $errors;
    }

    /**
     * The mock's `fullValidation`: `validate()` + optional-extra linkage +
     * quotation validity, approved customer price and pending overrides.
     * De-duplicated, order kept.
     *
     * @param  array<string, mixed>  $version
     * @return list<string>
     */
    public static function fullValidate(array $version, ProposalValidationContext $ctx): array
    {
        $errors = self::validate($version, $ctx);
        $packages = self::list($version['packages'] ?? []);

        foreach ($packages as $p) {
            $name = self::str($p['name'] ?? '');
            $lineIds = array_map(fn (array $l): string => self::str($l['id'] ?? ''), self::list($p['lines'] ?? []));
            foreach (self::list($p['optional'] ?? []) as $o) {
                $id = self::str($o['id'] ?? '');
                $linked = false;
                foreach ($lineIds as $lineId) {
                    if (str_starts_with($id, $lineId.':')) {
                        $linked = true;
                        break;
                    }
                }
                if (! $linked) {
                    $errors[] = "{$name}: optional extra “".self::str($o['title'] ?? '').'” is not linked to a service in this package.';
                }
            }
        }

        $validUntil = self::str($version['validUntil'] ?? '');
        foreach ($packages as $p) {
            $name = self::str($p['name'] ?? '');
            foreach (self::list($p['lines'] ?? []) as $l) {
                $title = self::str($l['title'] ?? '');
                $q = $ctx->quotations[self::str($l['quotationId'] ?? '')] ?? null;
                $lineVersion = self::int($l['quotationVersion'] ?? 0);
                $vValid = $q['versionValidUntil'][$lineVersion] ?? null;
                if ($vValid !== null && $validUntil > $vValid) {
                    $errors[] = "{$name}: proposal validity ({$validUntil}) is after the quotation validity for {$title} ({$vValid}).";
                }
                $pricing = $q['activePricing'] ?? null;
                if ($pricing !== null && $pricing['quotationVersion'] === $lineVersion && $pricing['customerPrice'] !== self::int($l['customerAmount'] ?? 0)) {
                    $errors[] = "{$name}: {$title} price differs from the approved customer price (".Money::formatInr($pricing['customerPrice']).'). Change prices on the quotation.';
                }
                if ($q !== null && ($q['pendingOverride'] ?? false)) {
                    $errors[] = "{$name}: a price override on ".($q['reference'] ?? '').' is waiting for approval.';
                }
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * Approval needed (mock `needsApproval`): threshold 0 → always; else any
     * package's full total above the threshold.
     *
     * @param  array<string, mixed>  $version
     */
    public static function needsApproval(array $version, int $thresholdPaise): bool
    {
        if ($thresholdPaise === 0) {
            return true;
        }
        foreach (self::list($version['packages'] ?? []) as $pkg) {
            if (self::calculatePackage($pkg, $version)['total'] > $thresholdPaise) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array<string, mixed>> */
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

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : (is_scalar($v) ? (string) $v : '');
    }
}
