<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Support;

use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Modules\Sourcing\Models\QuotationRequestFollowUp;
use Illuminate\Support\Facades\DB;

/**
 * Console `InvitationView` (M2 spec § 4.2, mock `invitationView`): the
 * invitation with its follow-ups, plus `partnerName`, `partnerCity`, the
 * newest main quotation (`quotationId`, `quotationStatus`) and
 * `requirementsChanged` (the partner saw an older requirement revision and
 * the invitation is still live). Optional keys are left out when empty.
 *
 * `forServiceRequest()` has a frozen signature (spec § 11.2); lists use
 * `forServiceRequests()` / `present()` to stay at a fixed number of queries.
 */
final class InvitationViews
{
    /** Statuses for which a newer requirement revision is flagged (mock). */
    private const CHANGE_FLAGGED = ['sent', 'viewed', 'accepted', 'quoted', 'clarification_requested'];

    /** @return list<array<string, mixed>> */
    public static function forServiceRequest(ServiceRequest $sr): array
    {
        return self::forServiceRequests([$sr->id])[$sr->id];
    }

    /**
     * Invitation views of several service requests (oldest first), keyed by
     * service request id; every requested id has an entry.
     *
     * @param  list<string>  $serviceRequestIds
     * @return array<string, list<array<string, mixed>>>
     */
    public static function forServiceRequests(array $serviceRequestIds): array
    {
        $out = array_fill_keys($serviceRequestIds, []);
        if ($serviceRequestIds === []) {
            return $out;
        }
        $invitations = array_values(QuotationRequest::query()
            ->whereIn('service_request_id', $serviceRequestIds)
            ->orderBy('sent_at')->orderBy('id')
            ->get()->all());
        foreach (self::present($invitations) as $i => $view) {
            $out[$invitations[$i]->service_request_id][] = $view;
        }

        return $out;
    }

    /**
     * @param  list<QuotationRequest>  $invitations
     * @return list<array<string, mixed>> one view per invitation, same order
     */
    public static function present(array $invitations): array
    {
        if ($invitations === []) {
            return [];
        }
        $ids = array_map(fn (QuotationRequest $i): string => $i->id, $invitations);
        $srIds = array_values(array_unique(array_map(fn (QuotationRequest $i): string => $i->service_request_id, $invitations)));
        $partnerIds = array_values(array_unique(array_map(fn (QuotationRequest $i): string => $i->partner_id, $invitations)));

        $partners = DB::table('service_partners')->whereIn('id', $partnerIds)->get(['id', 'business_name', 'city'])->keyBy('id');

        /** @var array<string, int> $latest */
        $latest = DB::table('requirement_revisions')
            ->whereIn('service_request_id', $srIds)
            ->groupBy('service_request_id')
            ->selectRaw('service_request_id, max(version) as v')
            ->pluck('v', 'service_request_id')
            ->map(fn ($v): int => (int) $v)
            ->all();

        // Newest main (non-alternative) quotation per invitation.
        $quotations = [];
        foreach (DB::table('quotations')->whereIn('quotation_request_id', $ids)->whereNull('alternative_of')
            ->orderBy('created_at')->orderBy('id')->get(['id', 'quotation_request_id', 'status']) as $q) {
            $quotations[(string) $q->quotation_request_id] = $q;
        }

        $followUps = [];
        foreach (QuotationRequestFollowUp::query()->whereIn('quotation_request_id', $ids)->orderBy('created_at')->orderBy('id')->get() as $f) {
            $followUps[$f->quotation_request_id][] = array_filter([
                'at' => $f->created_at->toIso8601ZuluString(),
                'byId' => $f->by_id,
                'note' => $f->note,
            ], fn ($v) => $v !== null && $v !== '');
        }

        $out = [];
        foreach ($invitations as $i) {
            $p = $partners->get($i->partner_id);
            $q = $quotations[$i->id] ?? null;
            $out[] = array_filter([
                'id' => $i->id,
                'serviceRequestId' => $i->service_request_id,
                'eventId' => $i->event_id,
                'partnerId' => $i->partner_id,
                'status' => $i->status->value,
                'sentAt' => $i->sent_at->toIso8601ZuluString(),
                'sentById' => $i->sent_by_id,
                'invitedByCustomer' => $i->invited_by_customer_id !== null,
                'viewedAt' => $i->viewed_at?->toIso8601ZuluString(),
                'respondedAt' => $i->responded_at?->toIso8601ZuluString(),
                'deadline' => $i->deadline?->toIso8601ZuluString(),
                'declineReason' => $i->decline_reason,
                'clarificationQuestion' => $i->clarification_question,
                'clarificationAnswer' => $i->clarification_answer,
                'requirementVersionSeen' => $i->requirement_version_seen,
                'matchedBy' => $i->matched_by,
                'followUps' => $followUps[$i->id] ?? [],
                'version' => $i->version,
                'partnerName' => $p !== null ? (string) $p->business_name : 'Unknown partner',
                'partnerCity' => $p !== null ? (string) $p->city : '',
                'quotationId' => $q !== null ? (string) $q->id : null,
                'quotationStatus' => $q !== null ? (string) $q->status : null,
                'requirementsChanged' => $i->requirement_version_seen < ($latest[$i->service_request_id] ?? 1)
                    && in_array($i->status->value, self::CHANGE_FLAGGED, true),
            ], fn ($v) => $v !== null);
        }

        return $out;
    }
}
