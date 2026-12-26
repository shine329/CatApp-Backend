<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Queries;

use App\Modules\Bookings\Http\Partner\PartnerBookingPresenter;
use App\Modules\Bookings\Http\Partner\PartnerBookingQuery;
use App\Modules\Comms\Support\Unread;
use App\Modules\Partners\Http\Partner\OwnProfileResource;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\PartnerRequestViews;
use App\Modules\Quotations\Support\QuotationPresenter;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;

/**
 * Partner workspace reads (spec § 4.3; mock `partnerRequests`,
 * `partnerQuotations`, `partnerOverview`), always scoped to the partner.
 */
final class PartnerWorkspace
{
    public const MAX_REQUESTS = 200;

    /** Quotation list filters (mock `partnerQuotations`). */
    private const QUOTATION_FILTERS = [
        'draft' => ['draft'],
        'review' => ['submitted', 'under_review'],
        'revision' => ['revision_requested'],
        'approved' => ['approved'],
        'closed' => ['rejected', 'withdrawn', 'superseded', 'expired'],
    ];

    /**
     * `GET /partner/requests?filter=new|open|all` — newest first, at most 200.
     *
     * @return list<array<string, mixed>>
     */
    public function requests(ServicePartner $partner, ?string $filter): array
    {
        $query = QuotationRequest::query()->where('partner_id', $partner->id);
        if ($filter === 'new') {
            $query->whereIn('status', [InvitationStatus::Sent->value, InvitationStatus::Viewed->value]);
        } elseif ($filter === 'open') {
            $query->whereIn('status', InvitationStatus::openValues());
        }

        return PartnerRequestViews::many($query->orderByDesc('sent_at')->orderByDesc('id')->limit(self::MAX_REQUESTS)->get());
    }

    /**
     * `GET /partner/quotations?filter=…` — `PartnerQuotationView[]`, most recently updated first.
     *
     * @return list<array<string, mixed>>
     */
    public function quotations(ServicePartner $partner, ?string $filter): array
    {
        $query = Quotation::query()->where('partner_id', $partner->id);
        if ($filter !== null && isset(self::QUOTATION_FILTERS[$filter])) {
            $query->whereIn('status', self::QUOTATION_FILTERS[$filter]);
        }
        $quotations = $query->orderByDesc('updated_at')->orderByDesc('id')->get();

        $invitations = QuotationRequest::query()->whereIn('id', $quotations->pluck('quotation_request_id')->unique()->values()->all())->get();
        $requests = [];
        foreach (PartnerRequestViews::many($invitations) as $i => $view) {
            $requests[$invitations[$i]->id] = $view;
        }

        $out = [];
        foreach ($quotations as $q) {
            $out[] = [
                'quotation' => QuotationPresenter::partner($q, full: true),
                'request' => $requests[$q->quotation_request_id],
            ];
        }

        return $out;
    }

    /**
     * `GET /partner/overview` — `PartnerOverview`. Bookings are live (M3):
     * `upcomingBookings` counts the partner's upcoming bookings (as
     * `/partner/bookings?filter=upcoming`) and `upcoming` lists the first five
     * as partner `BookingRow`s. Settlements are not
     * built (M3 decision U2), so `outstandingSettlement` stays 0.
     *
     * @return array<string, mixed>
     */
    public function overview(ServicePartner $partner): array
    {
        $invitations = QuotationRequest::query()->where('partner_id', $partner->id);
        $quotations = Quotation::query()->where('partner_id', $partner->id);
        $upcoming = PartnerBookingQuery::for($partner->id, 'upcoming');

        return [
            'partner' => (new OwnProfileResource($partner))->resolve(request()),
            'counts' => [
                'newRequests' => (clone $invitations)->where('status', InvitationStatus::Sent->value)->count(),
                'awaitingResponse' => (clone $invitations)->whereIn('status', InvitationStatus::openValues())->count(),
                'underReview' => (clone $quotations)->whereIn('status', QuotationStatus::openValues())->count(),
                'revisionRequested' => (clone $quotations)->where('status', QuotationStatus::RevisionRequested->value)->count(),
                'upcomingBookings' => (clone $upcoming)->reorder()->count(),
                'unreadMessages' => Unread::forPartner($partner->id),
            ],
            'outstandingSettlement' => 0,
            'upcoming' => PartnerBookingPresenter::rows((clone $upcoming)->limit(5)->get()),
            'recentRequests' => PartnerRequestViews::many(
                (clone $invitations)->orderByDesc('sent_at')->orderByDesc('id')->limit(5)->get(),
            ),
        ];
    }
}
