<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Http\App;

use App\Modules\Bookings\Integration\PartnerRatings;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\CustomerVisibility;
use App\Shared\Money\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The app's `AppQuotation` (M3b § A3), an allow-list. Never the partner
 * payable, commission, margin, pricing reason, negotiation notes, the
 * partner's notes to CatApp, the review log or any partner contact detail.
 *
 * `{id, reference, serviceRequestId, serviceCategoryId, version, status,
 * partner {partnerId, displayName, logoUrl, verified, rating, reviewCount},
 * packageName, summary, inclusions[], exclusions[], terms[],
 * cancellationTerms, validUntil, submittedAt, price, optionalExtras[]
 * {id, title, description, priceWithTax}, canAccept, statusMessage}`.
 *
 * `status`: `accepted` (live direct acceptance by the customer), `available`
 * (customer-visible), else `not_selected` (superseded), `expired`, or
 * `withdrawn` (anything else no longer on offer). `price` is the customer
 * price, tax included (the pricing pinned at acceptance for `accepted`);
 * `priceBreakdown` is never sent (the stored breakdown is the partner's).
 */
final class AppQuotationPresenter
{
    public const MSG_AVAILABLE = 'Valid until %s. Accept it to book this partner.';

    public const MSG_ACCEPTED = 'You accepted this quotation. Booking %s is being confirmed.';

    public const MSG_ACCEPTED_NO_BOOKING = 'You accepted this quotation.';

    public const MSG_NOT_SELECTED = 'You went ahead with another option for this service.';

    public const MSG_EXPIRED = 'This quotation has expired.';

    public const MSG_WITHDRAWN = 'This quotation is no longer available.';

    /**
     * @param  iterable<Quotation>  $quotations
     * @return list<array<string, mixed>> in input order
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
        $reasons = CustomerVisibility::reasons($list);

        $accepted = [];
        foreach (DB::table('accepted_lines as a')
            ->leftJoin('bookings as b', 'b.id', '=', 'a.booking_id')
            ->whereIn('a.quotation_id', $ids)->where('a.source', 'quotation')->whereNull('a.released_at')
            ->get(['a.quotation_id', 'a.quotation_version', 'a.pricing_decision_id', 'b.reference']) as $row) {
            $accepted[(string) $row->quotation_id] = $row;
        }

        $pricingIds = array_values(array_filter(array_map(fn ($r): ?string => $r->pricing_decision_id !== null ? (string) $r->pricing_decision_id : null, $accepted)));
        $prices = [];
        foreach (PricingDecision::query()->whereIn('quotation_id', $ids)->where('status', PricingStatus::Active->value)->get(['quotation_id', 'customer_price']) as $p) {
            $prices[$p->quotation_id] = $p->customer_price;
        }
        $pinned = $pricingIds === [] ? [] : PricingDecision::query()->whereIn('id', $pricingIds)->pluck('customer_price', 'id')->all();

        $versions = [];
        $pairs = [];
        foreach ($list as $q) {
            $n = isset($accepted[$q->id]) ? (int) $accepted[$q->id]->quotation_version : ($q->approved_version ?? $q->current_version);
            $pairs[] = [$q->id, $n];
        }
        foreach (DB::table('quotation_versions')->where(function ($w) use ($pairs): void {
            foreach ($pairs as [$id, $n]) {
                $w->orWhere(fn ($x) => $x->where('quotation_id', $id)->where('version', $n));
            }
        })->get(['quotation_id', 'version', 'content']) as $v) {
            $content = is_string($v->content) ? json_decode($v->content, true) : null;
            $versions[(string) $v->quotation_id] = ['version' => (int) $v->version, 'content' => is_array($content) ? $content : []];
        }

        $partnerIds = array_values(array_unique(array_map(fn (Quotation $q): string => $q->partner_id, $list)));
        $partners = ServicePartner::query()->whereIn('id', $partnerIds)->get(['id', 'business_name', 'verification_status'])->keyBy('id');
        $ratings = PartnerRatings::forMany($partnerIds);

        $out = [];
        foreach ($list as $q) {
            $row = $accepted[$q->id] ?? null;
            $status = match (true) {
                $row !== null => 'accepted',
                $reasons[$q->id] === CustomerVisibility::VISIBLE => 'available',
                $q->status === QuotationStatus::Superseded => 'not_selected',
                $reasons[$q->id] === CustomerVisibility::EXPIRED => 'expired',
                default => 'withdrawn',
            };
            $v = $versions[$q->id] ?? ['version' => $q->approved_version ?? $q->current_version, 'content' => []];
            $c = $v['content'];
            $validUntil = is_string($c['validUntil'] ?? null) && $c['validUntil'] !== '' ? $c['validUntil'] : null;
            $price = $row !== null && $row->pricing_decision_id !== null
                ? ($pinned[(string) $row->pricing_decision_id] ?? null)
                : ($prices[$q->id] ?? null);
            /** @var ServicePartner|null $partner */
            $partner = $partners->get($q->partner_id);
            $rating = $ratings[$q->partner_id] ?? ['rating' => null, 'reviewCount' => 0];

            $out[] = [
                'id' => $q->id,
                'reference' => $q->reference,
                'serviceRequestId' => $q->service_request_id,
                'serviceCategoryId' => $q->service_category_id,
                'version' => $v['version'],
                'status' => $status,
                'partner' => [
                    'partnerId' => $q->partner_id,
                    'displayName' => $partner !== null ? $partner->business_name : '',
                    'logoUrl' => null,
                    'verified' => $partner !== null && $partner->verification_status === VerificationStatus::Verified,
                    'rating' => $rating['rating'],
                    'reviewCount' => $rating['reviewCount'],
                ],
                'packageName' => self::str($c['packageName'] ?? null),
                'summary' => self::str($c['description'] ?? null),
                'inclusions' => self::strings($c['inclusions'] ?? []),
                'exclusions' => self::strings($c['exclusions'] ?? []),
                'terms' => self::lines(self::str($c['terms'] ?? null)),
                'cancellationTerms' => self::str($c['cancellationTerms'] ?? null),
                'validUntil' => $validUntil,
                'submittedAt' => $q->submitted_at?->toIso8601ZuluString(),
                'price' => $price,
                'optionalExtras' => self::extras($c),
                'canAccept' => $status === 'available',
                'statusMessage' => match ($status) {
                    'available' => sprintf(self::MSG_AVAILABLE, $validUntil !== null ? Carbon::parse($validUntil)->format('j M Y') : '—'),
                    'accepted' => $row->reference !== null ? sprintf(self::MSG_ACCEPTED, (string) $row->reference) : self::MSG_ACCEPTED_NO_BOOKING,
                    'not_selected' => self::MSG_NOT_SELECTED,
                    'expired' => self::MSG_EXPIRED,
                    default => self::MSG_WITHDRAWN,
                },
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function one(Quotation $q): array
    {
        return self::many([$q])[0];
    }

    /**
     * Optional extras at the customer's price: price + tax, passed through to
     * the partner at 100 % (as proposal extras).
     *
     * @param  array<mixed>  $content
     * @return list<array{id: string, title: string, description: string|null, priceWithTax: int}>
     */
    public static function extras(array $content): array
    {
        $out = [];
        foreach ((array) ($content['optional'] ?? []) as $o) {
            if (! is_array($o) || ! is_string($o['id'] ?? null)) {
                continue;
            }
            $price = is_int($o['price'] ?? null) ? $o['price'] : 0;
            $tax = is_int($o['taxBp'] ?? null) ? $o['taxBp'] : 0;
            $description = self::str($o['description'] ?? null);
            $out[] = [
                'id' => $o['id'],
                'title' => self::str($o['title'] ?? null),
                'description' => $description !== '' ? $description : null,
                'priceWithTax' => $price + Money::percentOf($price, $tax),
            ];
        }

        return $out;
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    /** @return list<string> */
    private static function strings(mixed $v): array
    {
        return array_values(array_filter(array_map(fn ($x): string => is_scalar($x) ? trim((string) $x) : '', is_array($v) ? $v : []), fn (string $s): bool => $s !== ''));
    }

    /** @return list<string> one entry per non-empty line (bullets stripped) */
    private static function lines(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim(preg_replace('/^\s*(?:[-*•]|\d+[.)])\s+/u', '', $line) ?? $line);
            if ($line !== '') {
                $out[] = $line;
            }
        }

        return $out;
    }
}
