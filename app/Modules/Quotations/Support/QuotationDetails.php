<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Http\Admin\ServiceRequestPresenter;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Models\QuotationVersion;
use App\Modules\Sourcing\Support\PartnerStats;
use App\Shared\Money\Money;
use App\Shared\Money\QuotationCalculator;

/**
 * Staff read models (spec § 4.4): `QuotationDetail` (mock `quotationDetail`)
 * and the service request comparison (mock `compareQuotations`). Finance
 * figures need `internal.finance.view`.
 */
final class QuotationDetails
{
    /** @return array<string, mixed> `QuotationDetail` */
    public static function detail(Quotation $q, User $viewer): array
    {
        $seeFinance = $viewer->hasAnyPermission('internal.finance.view');
        /** @var Event $e */
        $e = Event::query()->findOrFail($q->event_id);
        /** @var ServicePartner $p */
        $p = ServicePartner::query()->findOrFail($q->partner_id);
        /** @var ServiceRequest $sr */
        $sr = ServiceRequest::query()->findOrFail($q->service_request_id);
        $stats = PartnerStats::for($p->id);

        /** @var QuotationVersion $v */
        $v = $q->versionRow($q->approved_version ?? $q->current_version);
        $commission = QuotationCommission::resolve($v->total, $p->id, $q->service_category_id, BusinessDate::today());

        return [
            'quotation' => QuotationPresenter::admin($q, $seeFinance),
            'partner' => array_filter([
                'id' => $p->id,
                'reference' => $p->reference,
                'businessName' => $p->business_name,
                'city' => $p->city,
                'verification' => $p->verification_status->value,
                'logoColor' => $p->logo_color,
                'rating' => $stats['rating'] ?? ($p->rating_avg !== null ? (float) $p->rating_avg : null),
                'responseRate' => $stats['responseRate'],
                'completedBookings' => $stats['completed'],
            ], fn ($x) => $x !== null),
            'event' => array_filter([
                'id' => $e->id,
                'reference' => $e->reference ?? '',
                'name' => $e->name,
                'date' => $e->dateString(),
                'location' => $e->location,
                'guestCount' => $e->guest_count,
                'customerName' => Customer::query()->whereKey($e->customer_id)->value('name') ?? '',
            ], fn ($x) => $x !== null),
            'serviceRequest' => ServiceRequestPresenter::views([$sr])[0],
            'suggestedCommission' => $seeFinance ? $commission->amount : 0,
            'commissionSource' => $seeFinance ? $commission->label() : '',
            // M3b § A4: what the customer sees (price = the active pricing's customerPrice) and a direct acceptance.
            'customerVisibility' => CustomerVisibility::block($q),
            'acceptedByCustomer' => CustomerVisibility::acceptedByCustomer($q),
            'permissions' => [
                'review' => $viewer->hasAnyPermission('quotations.review'),
                'approve' => $viewer->hasAnyPermission('quotations.approve'),
                'overridePrice' => $viewer->hasAnyPermission('pricing.override'),
                'seeFinance' => $seeFinance,
            ],
        ];
    }

    /**
     * `{service, eventName, eventId, columns}`: one column per quotation of the
     * service request with a version, except withdrawn and superseded ones.
     *
     * @return array<string, mixed>
     */
    public static function comparison(ServiceRequest $sr, Event $event, User $viewer): array
    {
        $seeFinance = $viewer->hasAnyPermission('internal.finance.view');
        $quotations = Quotation::query()
            ->where('service_request_id', $sr->id)
            ->where('current_version', '>', 0)
            ->whereNotIn('status', [QuotationStatus::Withdrawn->value, QuotationStatus::Superseded->value])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $partners = ServicePartner::query()->whereIn('id', $quotations->pluck('partner_id')->unique()->values()->all())->get()->keyBy('id');
        $active = PricingDecision::query()->whereIn('quotation_id', $quotations->pluck('id')->all())->where('status', 'active')->get()->keyBy('quotation_id');
        $stats = [];

        $columns = [];
        foreach ($quotations as $q) {
            /** @var QuotationVersion $v */
            $v = $q->latestVersion();
            $c = $v->content;
            $b = QuotationCalculator::calculate($c);
            /** @var ServicePartner $p */
            $p = $partners->get($q->partner_id);
            $st = $stats[$p->id] ??= PartnerStats::for($p->id);
            /** @var PricingDecision|null $pr */
            $pr = $active->get($q->id);
            $advance = is_array($c['advance'] ?? null) ? $c['advance'] : [];

            $column = [
                'quotationId' => $q->id,
                'reference' => $q->reference,
                'partnerName' => $p->business_name,
                'partnerRating' => $st['rating'] ?? ($p->rating_avg !== null ? (float) $p->rating_avg : null),
                'partnerResponseRate' => $st['responseRate'],
                'completedBookings' => $st['completed'],
                'status' => $q->status->value,
                'version' => $v->version,
                'packageName' => (string) ($c['packageName'] ?? ''),
                'base' => $b['itemsBase'],
                'charges' => $b['charges'],
                'discount' => $b['discountTotal'],
                'taxes' => $b['taxTotal'],
                'total' => $b['baseTotal'],
                'customerPrice' => $pr?->customer_price,
                'complimentary' => array_values(array_map(fn ($x): string => (string) ($x['title'] ?? ''), (array) ($c['complimentary'] ?? []))),
                'optional' => array_values(array_map(fn ($o): array => ['title' => (string) ($o['title'] ?? ''), 'price' => (int) ($o['price'] ?? 0)], (array) ($c['optional'] ?? []))),
                'inclusions' => array_values((array) ($c['inclusions'] ?? [])),
                'exclusions' => array_values((array) ($c['exclusions'] ?? [])),
                'availability' => ($c['availabilityConfirmed'] ?? false) === true
                    ? 'Confirmed'.(is_string($c['availabilityNote'] ?? null) && $c['availabilityNote'] !== '' ? ' — '.$c['availabilityNote'] : '')
                    : 'Not confirmed',
                'cancellationTerms' => (string) ($c['cancellationTerms'] ?? ''),
                'advance' => isset($advance['fixedAmount']) ? Money::formatInr((int) $advance['fixedAmount']) : Money::formatPercent((int) ($advance['basisPoints'] ?? 0)),
                'validUntil' => (string) ($c['validUntil'] ?? ''),
            ];
            if ($seeFinance) {
                $column['partnerPayable'] = $pr !== null ? $pr->partner_payable : $b['baseTotal'];
            }
            $columns[] = array_filter($column, fn ($x) => $x !== null);
        }

        return [
            'service' => ServiceRequestPresenter::views([$sr])[0],
            'eventName' => $event->name,
            'eventId' => $event->id,
            'columns' => $columns,
        ];
    }
}
