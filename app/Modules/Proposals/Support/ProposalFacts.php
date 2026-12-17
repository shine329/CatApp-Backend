<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Support;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Models\QuotationVersion;
use App\Modules\Quotations\Support\ActivePricing;
use App\Shared\Money\ProposalCalculator;
use App\Shared\Money\ProposalValidationContext;
use App\Shared\Money\QuotationCalculator;

/**
 * Server facts the proposal rules read: the validation context of a draft
 * (mock `validationContext` + what `fullValidation` reads) and the builder
 * options of an event (mock `builderOptions`).
 */
final class ProposalFacts
{
    /**
     * @param  array<string, mixed>  $version
     */
    public static function validationContext(array $version, ?string $today = null): ProposalValidationContext
    {
        $ids = [];
        foreach ((array) ($version['packages'] ?? []) as $pkg) {
            foreach ((array) ($pkg['lines'] ?? []) as $l) {
                $ids[(string) ($l['quotationId'] ?? '')] = true;
            }
        }
        $ids = array_values(array_filter(array_keys($ids), fn (string $id): bool => strlen($id) === 26));

        $facts = [];
        if ($ids !== []) {
            $quotations = Quotation::query()->whereIn('id', $ids)->get();
            $versions = QuotationVersion::query()->whereIn('quotation_id', $ids)->get()->groupBy('quotation_id');
            $pricing = PricingDecision::query()->whereIn('quotation_id', $ids)
                ->whereIn('status', [PricingStatus::Active->value, PricingStatus::PendingApproval->value])
                ->get()->groupBy('quotation_id');
            $cancelled = ServiceRequest::query()->whereIn('id', $quotations->pluck('service_request_id')->all())
                ->whereNotNull('cancelled_at')->pluck('id')->flip()->all();

            foreach ($quotations as $q) {
                $byVersion = [];
                foreach ($versions->get($q->id, collect()) as $v) {
                    /** @var QuotationVersion $v */
                    $vu = $v->validUntil();
                    if ($vu !== null) {
                        $byVersion[$v->version] = $vu;
                    }
                }
                $active = null;
                $pending = false;
                foreach ($pricing->get($q->id, collect()) as $p) {
                    /** @var PricingDecision $p */
                    if ($p->status === PricingStatus::Active) {
                        $active = ['quotationVersion' => $p->quotation_version, 'customerPrice' => $p->customer_price];
                    } else {
                        $pending = true;
                    }
                }
                $facts[$q->id] = [
                    'status' => $q->status->value,
                    'approvedVersion' => $q->approved_version,
                    'validUntil' => $q->approved_version !== null ? ($byVersion[$q->approved_version] ?? null) : null,
                    'serviceRequestCancelled' => isset($cancelled[$q->service_request_id]),
                    'reference' => $q->reference,
                    'versionValidUntil' => $byVersion,
                    'activePricing' => $active,
                    'pendingOverride' => $pending,
                ];
            }
        }

        return new ProposalValidationContext($today ?? BusinessDate::today(), $facts);
    }

    /**
     * Full validation of a draft (mock `fullValidation`).
     *
     * @param  array<string, mixed>  $version
     * @return list<string>
     */
    public static function errors(array $version): array
    {
        return ProposalCalculator::fullValidate($version, self::validationContext($version));
    }

    /**
     * `BuilderQuotationOption[]`: per live service request, its approved
     * quotations with an approved version. Partner payables only with finance.
     *
     * @return list<array<string, mixed>>
     */
    public static function builderOptions(Event $event, bool $seeFinance): array
    {
        $srs = ServiceRequest::query()->where('event_id', $event->id)->whereNull('cancelled_at')
            ->orderBy('sort_order')->orderBy('created_at')->orderBy('id')->get();
        $quotations = Quotation::query()->where('event_id', $event->id)
            ->where('status', QuotationStatus::Approved->value)
            ->whereNotNull('approved_version')
            ->orderBy('created_at')->orderBy('id')
            ->get()->groupBy('service_request_id');
        $services = CatalogNames::services(array_values($srs->pluck('service_category_id')->all()));
        $partnerIds = [];
        foreach ($quotations as $group) {
            foreach ($group as $q) {
                $partnerIds[] = $q->partner_id;
            }
        }
        /** @var array<string, string> $partners */
        $partners = $partnerIds === [] ? [] : ServicePartner::query()->whereIn('id', array_unique($partnerIds))->pluck('business_name', 'id')->all();

        $out = [];
        foreach ($srs as $sr) {
            $options = [];
            foreach ($quotations->get($sr->id, collect()) as $q) {
                /** @var Quotation $q */
                $v = $q->versionRow((int) $q->approved_version);
                if ($v === null) {
                    continue;
                }
                $pr = ActivePricing::for($q);
                $content = $v->content;
                $options[] = [
                    'quotationId' => $q->id,
                    'reference' => $q->reference,
                    'partnerId' => $q->partner_id,
                    'partnerName' => $partners[$q->partner_id] ?? '',
                    'version' => $v->version,
                    'packageName' => (string) ($content['packageName'] ?? ''),
                    'description' => (string) ($content['description'] ?? ''),
                    'inclusions' => array_values(array_map('strval', (array) ($content['inclusions'] ?? []))),
                    'customerPrice' => $pr !== null ? $pr->customer_price : $v->total,
                    'partnerPayable' => $seeFinance ? ($pr !== null ? $pr->partner_payable : $v->total) : 0,
                    'taxIncluded' => QuotationCalculator::calculate($content)['taxTotal'],
                    'validUntil' => $v->validUntil(),
                    'complimentary' => array_values(array_map(fn (array $c): array => array_filter([
                        'title' => (string) ($c['title'] ?? ''),
                        'indicativeValue' => isset($c['indicativeValue']) ? (int) $c['indicativeValue'] : null,
                    ], fn (mixed $x): bool => $x !== null), array_filter((array) ($content['complimentary'] ?? []), 'is_array'))),
                    'optional' => array_values(array_map(fn (array $o): array => [
                        'id' => (string) ($o['id'] ?? ''),
                        'title' => (string) ($o['title'] ?? ''),
                        'price' => (int) ($o['price'] ?? 0),
                        'taxBp' => (int) ($o['taxBp'] ?? 0),
                    ], array_filter((array) ($content['optional'] ?? []), 'is_array'))),
                ];
            }
            $out[] = [
                'serviceRequestId' => $sr->id,
                'serviceCategoryId' => $sr->service_category_id,
                'serviceName' => $services[$sr->service_category_id] ?? $sr->service_category_id,
                'quotations' => $options,
            ];
        }

        return $out;
    }
}
