<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Domain;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * The internal `ProposalVersion` value object (M2 spec § 1.5): the empty
 * draft of a new proposal (mock `emptyDraft`), and shape validation plus
 * allow-list normalisation of a draft sent by the console. Business rules
 * (approved quotations, prices, validity) are `ProposalCalculator::fullValidate`.
 */
final class ProposalDraft
{
    public const TIERS = ['essential', 'premium', 'luxury', 'custom'];

    public const INTRODUCTION = 'Thank you for planning with CatApp. Here are the options we have put together for you.';

    public const TERMS = 'Prices include applicable taxes unless stated. Services are delivered by the named CatApp partners.';

    public const CANCELLATION_TERMS = 'Cancellation terms of each service follow the partner quotation included in this proposal.';

    /**
     * Mock `emptyDraft`: settings from `config('catapp.sourcing')` (decision 4).
     *
     * @return array<string, mixed>
     */
    public static function empty(int $version, string $eventName, User $author): array
    {
        return [
            'version' => $version,
            'title' => "Proposal for {$eventName}",
            'introduction' => self::INTRODUCTION,
            'packages' => [],
            'allowPartialAcceptance' => true,
            'terms' => self::TERMS,
            'cancellationTerms' => self::CANCELLATION_TERMS,
            'paymentTerms' => (string) config('catapp.sourcing.proposal.payment_terms'),
            'advance' => [
                'basisPoints' => (int) config('catapp.sourcing.payments.default_advance_bp'),
                'dueDays' => (int) config('catapp.sourcing.payments.advance_due_days'),
            ],
            'validUntil' => Carbon::now(BusinessDate::TIMEZONE)->addDays((int) config('catapp.sourcing.proposal.default_validity_days'))->toDateString(),
            'taxes' => [],
            'createdById' => $author->id,
            'createdByName' => $author->name,
            'createdAt' => Carbon::now()->toIso8601ZuluString(),
        ];
    }

    /**
     * Shape check of a console draft (types, enums, lengths; spec § 1.5) and
     * normalisation to the allow-listed keys. Line money fields are kept as
     * sent; the caller overwrites them from server records. 422 with field
     * keys relative to the draft (`packages.0.lines.1.title`).
     *
     * @return array<string, mixed>
     */
    public static function normalize(mixed $draft): array
    {
        if (! is_array($draft)) {
            throw Errors::invalid(['draft' => ['Send the proposal draft.']]);
        }

        $validator = Validator::make($draft, self::rules());
        if ($validator->fails()) {
            /** @var array<string, list<string>> $errors */
            $errors = $validator->errors()->toArray();

            throw Errors::invalid($errors);
        }

        $packages = [];
        $errors = [];
        $packageIds = [];
        foreach (array_values((array) $draft['packages']) as $pi => $pkg) {
            /** @var array<string, mixed> $pkg */
            $id = (string) $pkg['id'];
            if (isset($packageIds[$id])) {
                $errors["packages.{$pi}.id"] = ['Package ids must be unique.'];
            }
            $packageIds[$id] = true;

            $lines = [];
            $lineIds = [];
            foreach (array_values((array) ($pkg['lines'] ?? [])) as $li => $l) {
                /** @var array<string, mixed> $l */
                $lineId = (string) $l['id'];
                if (isset($lineIds[$lineId])) {
                    $errors["packages.{$pi}.lines.{$li}.id"] = ['Line ids must be unique in a package.'];
                }
                $lineIds[$lineId] = true;
                $lines[] = [
                    'id' => $lineId,
                    'serviceRequestId' => (string) $l['serviceRequestId'],
                    'serviceCategoryId' => self::strOrNull($l['serviceCategoryId'] ?? null) ?? '',
                    'quotationId' => (string) $l['quotationId'],
                    'quotationVersion' => (int) $l['quotationVersion'],
                    'partnerId' => self::strOrNull($l['partnerId'] ?? null) ?? '',
                    'title' => (string) $l['title'],
                    'description' => self::strOrNull($l['description'] ?? null),
                    'inclusions' => array_values(array_map('strval', (array) ($l['inclusions'] ?? []))),
                    'customerAmount' => (int) ($l['customerAmount'] ?? 0),
                    'partnerPayable' => (int) ($l['partnerPayable'] ?? 0),
                    'taxIncluded' => (int) ($l['taxIncluded'] ?? 0),
                ];
            }

            $discount = null;
            if (is_array($pkg['discount'] ?? null)) {
                $discount = [
                    'label' => (string) ($pkg['discount']['label'] ?? ''),
                    'type' => (string) $pkg['discount']['type'],
                    'value' => (int) $pkg['discount']['value'],
                ];
            }

            $packages[] = [
                'id' => $id,
                'tier' => (string) $pkg['tier'],
                'name' => (string) $pkg['name'],
                'summary' => self::strOrNull($pkg['summary'] ?? null),
                'lines' => $lines,
                'discount' => $discount,
                'complimentary' => array_values(array_map(fn (array $c): array => array_filter([
                    'id' => (string) ($c['id'] ?? ''),
                    'title' => (string) $c['title'],
                    'description' => self::strOrNull($c['description'] ?? null),
                    'indicativeValue' => isset($c['indicativeValue']) ? (int) $c['indicativeValue'] : null,
                ], fn (mixed $v): bool => $v !== null), (array) ($pkg['complimentary'] ?? []))),
                'optional' => array_values(array_map(fn (array $o): array => [
                    'id' => (string) $o['id'],
                    'title' => (string) $o['title'],
                    'description' => self::strOrNull($o['description'] ?? null),
                    'price' => (int) $o['price'],
                    'taxBp' => (int) ($o['taxBp'] ?? 0),
                ], (array) ($pkg['optional'] ?? []))),
                'recommended' => (bool) ($pkg['recommended'] ?? false),
            ];
        }
        if ($errors !== []) {
            throw Errors::invalid($errors);
        }

        $advance = (array) $draft['advance'];

        return [
            'title' => (string) ($draft['title'] ?? ''),
            'introduction' => (string) ($draft['introduction'] ?? ''),
            'packages' => $packages,
            'allowPartialAcceptance' => (bool) $draft['allowPartialAcceptance'],
            'terms' => (string) ($draft['terms'] ?? ''),
            'cancellationTerms' => (string) ($draft['cancellationTerms'] ?? ''),
            'paymentTerms' => (string) ($draft['paymentTerms'] ?? ''),
            'advance' => array_filter([
                'basisPoints' => isset($advance['basisPoints']) ? (int) $advance['basisPoints'] : null,
                'fixedAmount' => isset($advance['fixedAmount']) ? (int) $advance['fixedAmount'] : null,
                'dueDays' => (int) ($advance['dueDays'] ?? 0),
            ], fn (?int $v): bool => $v !== null),
            'validUntil' => (string) $draft['validUntil'],
            'taxes' => array_values(array_map(fn (array $t): array => [
                'label' => (string) $t['label'],
                'basisPoints' => (int) $t['basisPoints'],
            ], (array) ($draft['taxes'] ?? []))),
            'changeSummary' => self::strOrNull($draft['changeSummary'] ?? null),
        ];
    }

    /** @return array<string, list<string>|string> */
    private static function rules(): array
    {
        $money = 'integer|min:0|max:1000000000000';

        return [
            'title' => 'nullable|string|max:200',
            'introduction' => 'nullable|string|max:5000',
            'packages' => 'present|array|max:6',
            'packages.*' => 'array',
            'packages.*.id' => 'required|string|min:1|max:64',
            'packages.*.tier' => 'required|string|in:'.implode(',', self::TIERS),
            'packages.*.name' => 'required|string|max:120',
            'packages.*.summary' => 'nullable|string|max:2000',
            'packages.*.recommended' => 'nullable|boolean',
            'packages.*.lines' => 'present|array|max:30',
            'packages.*.lines.*' => 'array',
            'packages.*.lines.*.id' => 'required|string|min:1|max:64',
            'packages.*.lines.*.serviceRequestId' => 'required|string|max:64',
            'packages.*.lines.*.serviceCategoryId' => 'nullable|string|max:64',
            'packages.*.lines.*.quotationId' => 'required|string|max:64',
            'packages.*.lines.*.quotationVersion' => 'required|integer|min:1',
            'packages.*.lines.*.partnerId' => 'nullable|string|max:64',
            'packages.*.lines.*.title' => 'required|string|max:255',
            'packages.*.lines.*.description' => 'nullable|string|max:5000',
            'packages.*.lines.*.inclusions' => 'nullable|array|max:50',
            'packages.*.lines.*.inclusions.*' => 'string|max:300',
            'packages.*.lines.*.customerAmount' => 'nullable|'.$money,
            'packages.*.lines.*.partnerPayable' => 'nullable|integer',
            'packages.*.lines.*.taxIncluded' => 'nullable|integer',
            'packages.*.discount' => 'nullable|array',
            'packages.*.discount.label' => 'nullable|string|max:80',
            'packages.*.discount.type' => 'required_with:packages.*.discount|string|in:flat,percent',
            'packages.*.discount.value' => 'required_with:packages.*.discount|'.$money,
            'packages.*.complimentary' => 'nullable|array|max:30',
            'packages.*.complimentary.*' => 'array',
            'packages.*.complimentary.*.id' => 'nullable|string|max:64',
            'packages.*.complimentary.*.title' => 'required|string|max:160',
            'packages.*.complimentary.*.description' => 'nullable|string|max:2000',
            'packages.*.complimentary.*.indicativeValue' => 'nullable|'.$money,
            'packages.*.optional' => 'nullable|array|max:30',
            'packages.*.optional.*' => 'array',
            'packages.*.optional.*.id' => 'required|string|min:1|max:129',
            'packages.*.optional.*.title' => 'required|string|max:160',
            'packages.*.optional.*.description' => 'nullable|string|max:2000',
            'packages.*.optional.*.price' => 'required|'.$money,
            'packages.*.optional.*.taxBp' => 'nullable|integer|min:0|max:10000',
            'allowPartialAcceptance' => 'required|boolean',
            'terms' => 'nullable|string|max:10000',
            'cancellationTerms' => 'nullable|string|max:10000',
            'paymentTerms' => 'nullable|string|max:10000',
            'advance' => 'required|array',
            'advance.basisPoints' => 'nullable|integer|min:0|max:10000',
            'advance.fixedAmount' => 'nullable|'.$money,
            'advance.dueDays' => 'required|integer|min:0|max:365',
            'validUntil' => 'required|date_format:Y-m-d',
            'taxes' => 'nullable|array|max:5',
            'taxes.*' => 'array',
            'taxes.*.label' => 'required|string|max:80',
            'taxes.*.basisPoints' => 'required|integer|min:0|max:5000',
            'changeSummary' => 'nullable|string|max:2000',
        ];
    }

    private static function strOrNull(mixed $v): ?string
    {
        return is_string($v) ? $v : null;
    }
}
