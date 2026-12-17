<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Events\Support\CatalogNames;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Models\QuotationVersion;
use App\Shared\Money\QuotationCalculator;
use Illuminate\Support\Facades\DB;

/**
 * Console `QuotationSummary` (mock `quotationSummary`) for the event
 * workspace, service-request views and the quotations list (M2 spec § 4.4,
 * § 7.6). Frozen signatures (spec § 11.2); `many()` is the batched builder.
 *
 * `packageName`/`validUntil`/counts come from the latest version, else the
 * draft (only `one()` can see a draft-only quotation; the event and list
 * views never include drafts, decision 11).
 */
final class QuotationSummaries
{
    /** @return array<string, mixed> one `QuotationSummary` */
    public static function one(Quotation $q): array
    {
        return self::many([$q])[0];
    }

    /** @return list<array<string, mixed>> summaries of the event's submitted quotations (never drafts) */
    public static function forEvent(string $eventId): array
    {
        $quotations = Quotation::query()
            ->where('event_id', $eventId)
            ->where('current_version', '>', 0)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return self::many($quotations->all());
    }

    /** @return array<string, int> service request id => number of quotations with at least one version */
    public static function countsByServiceRequest(string $eventId): array
    {
        /** @var array<string, int> $counts */
        $counts = DB::table('quotations')
            ->where('event_id', $eventId)
            ->where('current_version', '>', 0)
            ->groupBy('service_request_id')
            ->selectRaw('service_request_id, count(*) as n')
            ->pluck('n', 'service_request_id')
            ->map(fn ($n): int => (int) $n)
            ->all();

        return $counts;
    }

    /**
     * Summaries for many quotations in a fixed number of queries, in input order.
     *
     * @param  iterable<Quotation>  $quotations
     * @return list<array<string, mixed>>
     */
    public static function many(iterable $quotations): array
    {
        $list = [];
        foreach ($quotations as $q) {
            $list[] = $q;
        }
        if ($list === []) {
            return [];
        }

        $ids = array_map(fn (Quotation $q): string => $q->id, $list);

        $latest = [];
        $versioned = array_filter($list, fn (Quotation $q): bool => $q->current_version > 0);
        if ($versioned !== []) {
            $rows = QuotationVersion::query()
                ->where(function ($w) use ($versioned): void {
                    foreach ($versioned as $q) {
                        $w->orWhere(fn ($x) => $x->where('quotation_id', $q->id)->where('version', $q->current_version));
                    }
                })
                ->get();
            foreach ($rows as $v) {
                $latest[$v->quotation_id] = $v;
            }
        }

        $prices = [];
        foreach (PricingDecision::query()->whereIn('quotation_id', $ids)->where('status', PricingStatus::Active->value)->get() as $p) {
            $prices[$p->quotation_id] = $p->customer_price;
        }

        /** @var array<string, string> $partners */
        $partners = DB::table('service_partners')
            ->whereIn('id', array_values(array_unique(array_map(fn (Quotation $q): string => $q->partner_id, $list))))
            ->pluck('business_name', 'id')
            ->all();
        $services = CatalogNames::services(array_map(fn (Quotation $q): string => $q->service_category_id, $list));

        $out = [];
        foreach ($list as $q) {
            $v = $latest[$q->id] ?? null;
            /** @var array<string, mixed>|null $content */
            $content = $v !== null ? $v->content : $q->draft;
            $total = $v !== null ? $v->total : ($content !== null ? QuotationCalculator::calculate($content)['baseTotal'] : 0);
            $validUntil = $content['validUntil'] ?? null;

            $out[] = array_filter([
                'id' => $q->id,
                'reference' => $q->reference,
                'partnerId' => $q->partner_id,
                'partnerName' => $partners[$q->partner_id] ?? 'Unknown partner',
                'serviceRequestId' => $q->service_request_id,
                'serviceCategoryId' => $q->service_category_id,
                'serviceName' => $services[$q->service_category_id] ?? $q->service_category_id,
                'status' => $q->status->value,
                'packageName' => is_string($content['packageName'] ?? null) ? $content['packageName'] : '—',
                'latestVersion' => $v !== null ? $v->version : 0,
                'approvedVersion' => $q->approved_version,
                'total' => $total,
                'customerPrice' => $prices[$q->id] ?? null,
                'validUntil' => is_string($validUntil) && $validUntil !== '' ? $validUntil : null,
                'submittedAt' => $q->submitted_at?->toIso8601ZuluString(),
                'complimentaryCount' => count((array) ($content['complimentary'] ?? [])),
                'optionalCount' => count((array) ($content['optional'] ?? [])),
            ], fn ($x) => $x !== null);
        }

        return $out;
    }
}
