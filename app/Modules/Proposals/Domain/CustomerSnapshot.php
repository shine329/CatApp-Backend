<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Domain;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Proposals\Models\Proposal;
use App\Shared\Money\Money;
use App\Shared\Money\ProposalCalculator;

/**
 * The customer snapshot of a published version (M2 spec § 6, console
 * `toCustomerView` hardened by design § 8): built once at publish and stored
 * in `proposal_versions.customer_snapshot`; the app reads only this.
 *
 * An allow-list: every key is written explicitly. Never present: partner
 * payables, `taxIncluded`, quotation/partner ids, commission, revenue,
 * margins, internal notes, approval data, authors, partner contact details.
 * Partner business names are shown (decision 5).
 */
final class CustomerSnapshot
{
    /**
     * @param  array<string, mixed>  $internalVersion  the internal `ProposalVersion` being published
     * @return array<string, mixed>
     */
    public static function build(array $internalVersion, Event $event, Proposal $proposal): array
    {
        $packages = self::list($internalVersion['packages'] ?? []);
        $serviceIds = [];
        $partnerIds = [];
        foreach ($packages as $pkg) {
            foreach (self::list($pkg['lines'] ?? []) as $l) {
                $serviceIds[] = (string) ($l['serviceCategoryId'] ?? '');
                $partnerIds[] = (string) ($l['partnerId'] ?? '');
            }
        }
        $services = CatalogNames::services(array_values(array_unique($serviceIds)));
        /** @var array<string, string> $partners */
        $partners = $partnerIds === [] ? [] : ServicePartner::query()->whereIn('id', array_values(array_unique($partnerIds)))->pluck('business_name', 'id')->all();
        $advance = is_array($internalVersion['advance'] ?? null) ? $internalVersion['advance'] : [];

        return [
            'id' => $proposal->id,
            'reference' => $proposal->reference,
            'eventId' => $event->id,
            'version' => (int) ($internalVersion['version'] ?? 0),
            'title' => (string) ($internalVersion['title'] ?? ''),
            'introduction' => (string) ($internalVersion['introduction'] ?? ''),
            'publishedAt' => $internalVersion['publishedAt'] ?? null,
            'validUntil' => (string) ($internalVersion['validUntil'] ?? ''),
            'allowPartialAcceptance' => (bool) ($internalVersion['allowPartialAcceptance'] ?? false),
            'terms' => (string) ($internalVersion['terms'] ?? ''),
            'cancellationTerms' => (string) ($internalVersion['cancellationTerms'] ?? ''),
            'paymentTerms' => (string) ($internalVersion['paymentTerms'] ?? ''),
            'advance' => [
                'basisPoints' => isset($advance['basisPoints']) ? (int) $advance['basisPoints'] : null,
                'fixedAmount' => isset($advance['fixedAmount']) ? (int) $advance['fixedAmount'] : null,
                'dueDays' => (int) ($advance['dueDays'] ?? 0),
            ],
            'taxes' => array_map(fn (array $t): array => [
                'label' => (string) ($t['label'] ?? ''),
                'basisPoints' => (int) ($t['basisPoints'] ?? 0),
            ], self::list($internalVersion['taxes'] ?? [])),
            'changeSummary' => isset($internalVersion['changeSummary']) && is_string($internalVersion['changeSummary']) ? $internalVersion['changeSummary'] : null,
            'packages' => array_map(function (array $pkg) use ($internalVersion, $services, $partners): array {
                $b = ProposalCalculator::calculatePackage($pkg, $internalVersion);
                $discount = is_array($pkg['discount'] ?? null) ? $pkg['discount'] : null;

                return [
                    'id' => (string) $pkg['id'],
                    'tier' => (string) ($pkg['tier'] ?? 'custom'),
                    'name' => (string) ($pkg['name'] ?? ''),
                    'summary' => isset($pkg['summary']) && is_string($pkg['summary']) ? $pkg['summary'] : null,
                    'recommended' => (bool) ($pkg['recommended'] ?? false),
                    'discount' => $discount === null ? null : [
                        'label' => (string) ($discount['label'] ?? ''),
                        'type' => (string) ($discount['type'] ?? 'flat'),
                        'value' => (int) ($discount['value'] ?? 0),
                    ],
                    'lines' => array_map(fn (array $l): array => [
                        'id' => (string) $l['id'],
                        'serviceRequestId' => (string) ($l['serviceRequestId'] ?? ''),
                        'serviceCategoryId' => (string) ($l['serviceCategoryId'] ?? ''),
                        'serviceName' => $services[(string) ($l['serviceCategoryId'] ?? '')] ?? (string) ($l['serviceCategoryId'] ?? ''),
                        'title' => (string) ($l['title'] ?? ''),
                        'description' => isset($l['description']) && is_string($l['description']) ? $l['description'] : null,
                        'inclusions' => array_values(array_map('strval', (array) ($l['inclusions'] ?? []))),
                        'partnerName' => $partners[(string) ($l['partnerId'] ?? '')] ?? '',
                        'amount' => (int) ($l['customerAmount'] ?? 0),
                    ], self::list($pkg['lines'] ?? [])),
                    'complimentary' => array_map(fn (array $c): array => [
                        'title' => (string) ($c['title'] ?? ''),
                        'description' => isset($c['description']) && is_string($c['description']) ? $c['description'] : null,
                        'indicativeValue' => isset($c['indicativeValue']) ? (int) $c['indicativeValue'] : null,
                    ], self::list($pkg['complimentary'] ?? [])),
                    'optional' => array_map(function (array $o): array {
                        $id = (string) ($o['id'] ?? '');
                        $price = (int) ($o['price'] ?? 0);
                        $taxBp = (int) ($o['taxBp'] ?? 0);

                        return [
                            'id' => $id,
                            'lineId' => explode(':', $id, 2)[0],
                            'title' => (string) ($o['title'] ?? ''),
                            'description' => isset($o['description']) && is_string($o['description']) ? $o['description'] : null,
                            'price' => $price,
                            'taxBp' => $taxBp,
                            'priceWithTax' => $price + Money::percentOf($price, $taxBp),
                        ];
                    }, self::list($pkg['optional'] ?? [])),
                    'totals' => [
                        'subtotal' => $b['subtotal'],
                        'discount' => $b['discount'],
                        'extraTax' => $b['extraTax'],
                        'total' => $b['total'],
                        'advance' => $b['advance'],
                        'balance' => $b['balance'],
                        'complimentaryValue' => $b['complimentaryValue'],
                    ],
                ];
            }, $packages),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function list(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $out[] = $row;
            }
        }

        return $out;
    }
}
