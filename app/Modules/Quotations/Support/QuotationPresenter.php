<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Models\QuotationReview;
use App\Modules\Quotations\Models\QuotationVersion;
use App\Shared\Money\QuotationCalculator;

/**
 * Allow-list builders for quotations (spec § 4.3, § 4.4): the staff
 * `Quotation` (versions, pricing, review log, negotiation notes; never the
 * partner's working draft, decision 11) and the partner's `PartnerQuotation`
 * (versions and own draft; never pricing, review log or negotiation notes).
 */
final class QuotationPresenter
{
    /**
     * Console `QuotationVersion` + `breakdown` (spec § 4.4 addition: the
     * § 3.2 calculation without optional extras).
     *
     * @return array<string, mixed>
     */
    public static function version(QuotationVersion $v): array
    {
        return array_filter([
            'version' => $v->version,
            'kind' => $v->kind->value,
            'content' => $v->content,
            'total' => $v->total,
            'reason' => $v->reason,
            'authorId' => $v->author_id,
            'authorName' => $v->author_name,
            'createdAt' => $v->created_at->toIso8601ZuluString(),
            'partnerAgreed' => $v->partner_agreed,
            'breakdown' => self::breakdown($v->content),
        ], fn ($x) => $x !== null);
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    public static function breakdown(array $content): array
    {
        $b = QuotationCalculator::calculate($content);
        unset($b['selectedExtras']);

        return $b;
    }

    /**
     * Console `PricingDecision`. Without `internal.finance.view` the partner
     * payable, commission and platform revenue are 0 (spec § 4.4).
     *
     * @return array<string, mixed>
     */
    public static function pricing(PricingDecision $p, bool $seeFinance): array
    {
        return array_filter([
            'id' => $p->id,
            'quotationVersion' => $p->quotation_version,
            'partnerPayable' => $seeFinance ? $p->partner_payable : 0,
            'commission' => $seeFinance ? $p->commission : 0,
            'customerPrice' => $p->customer_price,
            'platformRevenue' => $seeFinance ? $p->platform_revenue : 0,
            'override' => $p->override,
            'overrideReason' => $p->override_reason,
            'status' => $p->status->value,
            'setById' => $p->maker_id,
            'setByName' => $p->maker_name,
            'approvedById' => $p->approvedById(),
            'at' => $p->created_at?->toIso8601ZuluString(),
        ], fn ($x) => $x !== null);
    }

    /** @return array<string, mixed> console `ReviewAction` */
    public static function review(QuotationReview $r): array
    {
        return array_filter([
            'id' => $r->id,
            'action' => $r->action,
            'note' => $r->note,
            'version' => $r->version,
            'byId' => $r->by_type === 'system' ? ReviewLog::SYSTEM_ID : $r->by_id,
            'byName' => $r->by_name,
            'at' => $r->created_at->toIso8601ZuluString(),
        ], fn ($x) => $x !== null);
    }

    /**
     * The staff `Quotation` (spec § 4.4). Loads versions, pricing and the
     * review log when not already loaded.
     *
     * @return array<string, mixed>
     */
    public static function admin(Quotation $q, bool $seeFinance): array
    {
        $q->loadMissing(['versions', 'pricingDecisions', 'reviews']);

        return array_filter([
            'id' => $q->id,
            'reference' => $q->reference,
            'eventId' => $q->event_id,
            'serviceRequestId' => $q->service_request_id,
            'invitationId' => $q->quotation_request_id,
            'partnerId' => $q->partner_id,
            'serviceCategoryId' => $q->service_category_id,
            'status' => $q->status->value,
            'versions' => array_values($q->versions->map(fn (QuotationVersion $v): array => self::version($v))->all()),
            'approvedVersion' => $q->approved_version,
            'pricing' => array_values($q->pricingDecisions->map(fn (PricingDecision $p): array => self::pricing($p, $seeFinance))->all()),
            'reviewLog' => array_values($q->reviews->map(fn (QuotationReview $r): array => self::review($r))->all()),
            'negotiationNotes' => $q->negotiation_notes,
            'alternativeOf' => $q->alternative_of,
            'revisionRequest' => $q->revision_request,
            'createdAt' => $q->created_at?->toIso8601ZuluString(),
            'submittedAt' => $q->submitted_at?->toIso8601ZuluString(),
            'updatedAt' => $q->updated_at?->toIso8601ZuluString(),
            'version' => $q->version,
        ], fn ($x) => $x !== null);
    }

    /**
     * The partner's `PartnerQuotation` (mock `pickPartnerQuotation`); with
     * `$full` also `createdAt, invitationId, serviceCategoryId, alternativeOf`
     * (the `PartnerQuotationView.quotation` shape).
     *
     * @return array<string, mixed>
     */
    public static function partner(Quotation $q, bool $full = false): array
    {
        $q->loadMissing('versions');

        $out = [
            'id' => $q->id,
            'reference' => $q->reference,
            'status' => $q->status->value,
            'versions' => array_values($q->versions->map(fn (QuotationVersion $v): array => self::version($v))->all()),
            'draft' => $q->draft,
            'approvedVersion' => $q->approved_version,
            'revisionRequest' => $q->revision_request,
            'updatedAt' => $q->updated_at?->toIso8601ZuluString(),
            'version' => $q->version,
        ];
        if ($full) {
            $out += [
                'createdAt' => $q->created_at?->toIso8601ZuluString(),
                'invitationId' => $q->quotation_request_id,
                'serviceCategoryId' => $q->service_category_id,
                'alternativeOf' => $q->alternative_of,
            ];
        }

        return array_filter($out, fn ($x) => $x !== null);
    }
}
