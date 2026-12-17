<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Events\Support\Errors;
use App\Shared\Money\QuotationCalculator;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Shape check and normalisation of a `QuotationContent` (spec § 1.5).
 *
 * Draft saves check the shape only (types, enums, lengths); the business
 * rules (`QuotationCalculator::validate`) run at submission, so ranges that
 * rule reports with its own message (negative prices, tax 0–50 %, …) are not
 * rejected here. Failures are 422 with field keys such as `items.0.unitPrice`.
 *
 * The result keeps only the known keys, with the console's defaults for
 * missing lists and strings, so stored content is always calculable.
 */
final class QuotationContentInput
{
    public const ITEM_METHODS = ['fixed', 'per_guest', 'per_plate', 'per_hour', 'per_day', 'per_unit', 'custom'];

    public const CHARGE_KINDS = ['transportation', 'service_staff', 'equipment', 'setup', 'accommodation', 'overtime', 'other'];

    /** Amounts (paise) are bounded so that no calculation can overflow. */
    private const MAX_MONEY = 1_000_000_000_000;

    private const MAX_BP = 100_000;

    /** Largest total the server accepts (₹10,000 crore); keeps every derived figure within 64 bits. */
    private const MAX_TOTAL = 100_000_000_000_000;

    /**
     * @param  string  $prefix  error-key prefix, e.g. `content.` for a nested body
     * @return array<string, mixed> normalised `QuotationContent`
     */
    public static function normalize(mixed $input, string $prefix = ''): array
    {
        if (! is_array($input) || ($input !== [] && array_is_list($input))) {
            throw Errors::invalid([rtrim($prefix, '.') !== '' ? rtrim($prefix, '.') : 'content' => ['Send the quotation content.']]);
        }

        $money = ['integer', 'between:-'.self::MAX_MONEY.','.self::MAX_MONEY];
        $bp = ['integer', 'between:-'.self::MAX_BP.','.self::MAX_BP];
        $id = ['required', 'string', 'min:1', 'max:64'];

        $validator = Validator::make($input, [
            'packageName' => ['nullable', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'items' => ['nullable', 'array', 'list', 'max:100'],
            'items.*' => ['array'],
            'items.*.id' => $id,
            'items.*.name' => ['nullable', 'string', 'max:160'],
            'items.*.description' => ['nullable', 'string', 'max:2000'],
            'items.*.method' => ['required', 'string', Rule::in(self::ITEM_METHODS)],
            'items.*.quantity' => ['required', 'numeric', 'between:-1000000,1000000', 'decimal:0,2'],
            'items.*.unit' => ['nullable', 'string', 'max:32'],
            'items.*.unitPrice' => ['required', ...$money],
            'items.*.discountBp' => ['nullable', ...$bp],
            'items.*.taxBp' => ['nullable', ...$bp],
            'charges' => ['nullable', 'array', 'list', 'max:30'],
            'charges.*' => ['array'],
            'charges.*.id' => $id,
            'charges.*.kind' => ['required', 'string', Rule::in(self::CHARGE_KINDS)],
            'charges.*.label' => ['nullable', 'string', 'max:160'],
            'charges.*.amount' => ['required', ...$money],
            'charges.*.taxBp' => ['nullable', ...$bp],
            'discount' => ['nullable', 'array'],
            'discount.label' => ['nullable', 'string', 'max:80'],
            'discount.type' => ['required_with:discount', 'string', Rule::in(['flat', 'percent'])],
            'discount.value' => ['required_with:discount', 'integer', 'between:0,'.self::MAX_MONEY],
            'complimentary' => ['nullable', 'array', 'list', 'max:30'],
            'complimentary.*' => ['array'],
            'complimentary.*.id' => $id,
            'complimentary.*.title' => ['nullable', 'string', 'max:160'],
            'complimentary.*.description' => ['nullable', 'string', 'max:2000'],
            'complimentary.*.indicativeValue' => ['nullable', 'integer', 'between:0,'.self::MAX_MONEY],
            'optional' => ['nullable', 'array', 'list', 'max:30'],
            'optional.*' => ['array'],
            'optional.*.id' => $id,
            'optional.*.title' => ['nullable', 'string', 'max:160'],
            'optional.*.description' => ['nullable', 'string', 'max:2000'],
            'optional.*.price' => ['required', ...$money],
            'optional.*.taxBp' => ['nullable', ...$bp],
            'inclusions' => ['nullable', 'array', 'list', 'max:50'],
            'inclusions.*' => ['string', 'max:300'],
            'exclusions' => ['nullable', 'array', 'list', 'max:50'],
            'exclusions.*' => ['string', 'max:300'],
            'terms' => ['nullable', 'string', 'max:10000'],
            'cancellationTerms' => ['nullable', 'string', 'max:10000'],
            'advance' => ['nullable', 'array'],
            'advance.basisPoints' => ['nullable', ...$bp],
            'advance.fixedAmount' => ['nullable', ...$money],
            'advance.dueDays' => ['nullable', 'integer', 'between:0,365'],
            'validUntil' => ['nullable', 'string', 'date_format:Y-m-d'],
            'availabilityConfirmed' => ['nullable', 'boolean'],
            'availabilityNote' => ['nullable', 'string', 'max:500'],
            'notesToCatApp' => ['nullable', 'string', 'max:2000'],
        ]);

        $errors = [];
        foreach ($validator->errors()->toArray() as $key => $messages) {
            $errors[$prefix.$key] = array_values(array_map('strval', (array) $messages));
        }

        // Ids are unique across items, charges, optional and complimentary extras
        // (line comments and proposal extras reference them).
        if ($errors === []) {
            $seen = [];
            foreach (['items', 'charges', 'optional', 'complimentary'] as $list) {
                foreach ((array) ($input[$list] ?? []) as $i => $row) {
                    $rowId = (string) ($row['id'] ?? '');
                    if (isset($seen[$rowId])) {
                        $errors["{$prefix}{$list}.{$i}.id"] = ['This id is already used in the quotation.'];
                    }
                    $seen[$rowId] = true;
                }
            }
        }

        if ($errors !== []) {
            throw Errors::invalid($errors);
        }

        $content = self::clean($input);

        try {
            $b = QuotationCalculator::calculate($content, array_map(fn (array $o): string => $o['id'], $content['optional']));
            $tooLarge = abs($b['total']) > self::MAX_TOTAL || abs($b['complimentaryValue']) > self::MAX_TOTAL;
        } catch (\TypeError|\ArithmeticError) {
            $tooLarge = true;
        }
        if ($tooLarge) {
            throw Errors::invalid([rtrim($prefix, '.') !== '' ? rtrim($prefix, '.') : 'items' => ['The amounts are too large.']]);
        }

        return $content;
    }

    /**
     * @param  array<array-key, mixed>  $in
     * @return array<string, mixed>
     */
    private static function clean(array $in): array
    {
        $str = fn (mixed $v): string => is_string($v) ? $v : '';
        $optStr = fn (array $row, string $key): array => isset($row[$key]) && is_string($row[$key]) ? [$key => $row[$key]] : [];
        $int = fn (mixed $v): int => (int) $v;
        $rows = fn (string $key): array => array_values(array_filter((array) ($in[$key] ?? []), 'is_array'));

        $items = array_map(fn (array $r): array => [
            'id' => (string) $r['id'],
            'name' => $str($r['name'] ?? null),
            ...$optStr($r, 'description'),
            'method' => (string) $r['method'],
            'quantity' => self::quantity($r['quantity']),
            'unit' => $str($r['unit'] ?? null),
            'unitPrice' => $int($r['unitPrice']),
            'discountBp' => $int($r['discountBp'] ?? 0),
            'taxBp' => $int($r['taxBp'] ?? 0),
        ], $rows('items'));

        $charges = array_map(fn (array $r): array => [
            'id' => (string) $r['id'],
            'kind' => (string) $r['kind'],
            'label' => $str($r['label'] ?? null),
            'amount' => $int($r['amount']),
            'taxBp' => $int($r['taxBp'] ?? 0),
        ], $rows('charges'));

        $complimentary = array_map(fn (array $r): array => [
            'id' => (string) $r['id'],
            'title' => $str($r['title'] ?? null),
            ...$optStr($r, 'description'),
            ...(isset($r['indicativeValue']) ? ['indicativeValue' => $int($r['indicativeValue'])] : []),
        ], $rows('complimentary'));

        $optional = array_map(fn (array $r): array => [
            'id' => (string) $r['id'],
            'title' => $str($r['title'] ?? null),
            ...$optStr($r, 'description'),
            'price' => $int($r['price']),
            'taxBp' => $int($r['taxBp'] ?? 0),
        ], $rows('optional'));

        $advanceIn = is_array($in['advance'] ?? null) ? $in['advance'] : [];
        $advance = [];
        if (isset($advanceIn['basisPoints'])) {
            $advance['basisPoints'] = $int($advanceIn['basisPoints']);
        }
        if (isset($advanceIn['fixedAmount'])) {
            $advance['fixedAmount'] = $int($advanceIn['fixedAmount']);
        }
        $advance['dueDays'] = $int($advanceIn['dueDays'] ?? 0);

        $out = [
            'packageName' => $str($in['packageName'] ?? null),
            'description' => $str($in['description'] ?? null),
            'items' => $items,
            'charges' => $charges,
        ];
        if (is_array($in['discount'] ?? null)) {
            $out['discount'] = [
                'label' => $str($in['discount']['label'] ?? null),
                'type' => (string) $in['discount']['type'],
                'value' => $int($in['discount']['value']),
            ];
        }

        return [
            ...$out,
            'complimentary' => $complimentary,
            'optional' => $optional,
            'inclusions' => array_values(array_map('strval', (array) ($in['inclusions'] ?? []))),
            'exclusions' => array_values(array_map('strval', (array) ($in['exclusions'] ?? []))),
            'terms' => $str($in['terms'] ?? null),
            'cancellationTerms' => $str($in['cancellationTerms'] ?? null),
            'advance' => $advance,
            'validUntil' => $str($in['validUntil'] ?? null),
            'availabilityConfirmed' => filter_var($in['availabilityConfirmed'] ?? false, FILTER_VALIDATE_BOOL),
            ...$optStr($in, 'availabilityNote'),
            ...$optStr($in, 'notesToCatApp'),
        ];
    }

    /** A whole quantity stays an int; fractional ones keep at most 2 decimals. */
    private static function quantity(mixed $q): int|float
    {
        $f = round((float) $q, 2);

        return floor($f) === $f ? (int) $f : $f;
    }
}
