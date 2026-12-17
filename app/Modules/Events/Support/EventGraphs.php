<?php

declare(strict_types=1);

namespace App\Modules\Events\Support;

use App\Modules\Events\Domain\EventGraph;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Builds the `EventGraph` of an event from its rows (M2 spec § 7.5):
 *
 *   - invitations: `quotation_requests` of the event `{serviceRequestId, status, deadline (ISO)}`;
 *   - quotations:  `{serviceRequestId, status, hasVersions}` (drafts included; the
 *                  derivation only looks at submitted/under_review/approved);
 *   - proposals:   `{status, reference, publishedServiceRequestIds}` from the
 *                  published version (`[]` when never published);
 *   - bookings:    one `{serviceRequestId, status: 'confirmation_pending'}` per
 *                  `accepted_lines` row not released and not yet a booking (M3
 *                  adds real bookings).
 *
 * The derivation itself (`StatusDerivation`, `NextAction`) is unchanged. For a
 * page of events, load the M2 facts once with `sourcingFacts()` and pass each
 * event's entry to `of()` to avoid four queries per event.
 *
 * @phpstan-import-type InvitationFacts from EventGraph
 * @phpstan-import-type QuotationFacts from EventGraph
 * @phpstan-import-type ProposalFacts from EventGraph
 * @phpstan-import-type BookingFacts from EventGraph
 *
 * @phpstan-type SourcingFacts array{invitations: list<InvitationFacts>, quotations: list<QuotationFacts>, proposals: list<ProposalFacts>, bookings: list<BookingFacts>}
 */
final class EventGraphs
{
    /**
     * @param  iterable<ServiceRequest>|null  $serviceRequests  defaults to the loaded `serviceRequests` relation
     * @param  SourcingFacts|null  $facts  preloaded M2 facts (from `sourcingFacts()`); loaded here when null
     */
    public static function of(Event $event, ?iterable $serviceRequests = null, ?array $facts = null): EventGraph
    {
        $srs = [];
        foreach ($serviceRequests ?? $event->serviceRequests as $sr) {
            $srs[] = [
                'id' => $sr->id,
                'cancelled' => $sr->cancelled_at !== null,
                'clarificationOpen' => $sr->clarification_open,
            ];
        }

        $facts ??= self::sourcingFacts([$event->id])[$event->id];

        return new EventGraph(
            event: [
                'isDraft' => $event->is_draft,
                'cancelled' => $event->cancelled_at !== null,
                'closed' => $event->closed_at !== null,
                'assignedExecutiveId' => $event->assigned_executive_id,
                'clarificationOpen' => $event->clarification_open,
                'verified' => $event->requirements_verified_at !== null,
                'date' => $event->dateString(),
            ],
            serviceRequests: $srs,
            invitations: $facts['invitations'],
            quotations: $facts['quotations'],
            proposals: $facts['proposals'],
            bookings: $facts['bookings'],
        );
    }

    /**
     * The M2 facts of several events in four queries. Every requested id has
     * an entry (empty lists when the event has no M2 rows).
     *
     * @param  list<string>  $eventIds
     * @return array<string, SourcingFacts>
     */
    public static function sourcingFacts(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        /** @var array<string, list<InvitationFacts>> $inv */
        $inv = [];
        /** @var array<string, list<QuotationFacts>> $quo */
        $quo = [];
        /** @var array<string, list<ProposalFacts>> $pro */
        $pro = [];
        /** @var array<string, list<BookingFacts>> $book */
        $book = [];

        $invitations = DB::table('quotation_requests')
            ->whereIn('event_id', $eventIds)
            ->orderBy('sent_at')->orderBy('id')
            ->get(['event_id', 'service_request_id', 'status', 'deadline']);
        foreach ($invitations as $i) {
            $inv[(string) $i->event_id][] = [
                'serviceRequestId' => (string) $i->service_request_id,
                'status' => (string) $i->status,
                'deadline' => $i->deadline !== null ? Carbon::parse((string) $i->deadline)->toIso8601ZuluString() : null,
            ];
        }

        $quotations = DB::table('quotations')
            ->whereIn('event_id', $eventIds)
            ->orderBy('created_at')->orderBy('id')
            ->get(['event_id', 'service_request_id', 'status', 'current_version']);
        foreach ($quotations as $q) {
            $quo[(string) $q->event_id][] = [
                'serviceRequestId' => (string) $q->service_request_id,
                'status' => (string) $q->status,
                'hasVersions' => (int) $q->current_version > 0,
            ];
        }

        $proposals = DB::table('proposals as p')
            ->leftJoin('proposal_versions as v', function ($join): void {
                $join->on('v.proposal_id', '=', 'p.id')->on('v.version', '=', 'p.published_version');
            })
            ->whereIn('p.event_id', $eventIds)
            ->orderBy('p.created_at')->orderBy('p.id')
            ->get(['p.event_id', 'p.status', 'p.reference', 'v.service_request_ids']);
        foreach ($proposals as $p) {
            $ids = is_string($p->service_request_ids) ? json_decode($p->service_request_ids, true) : null;
            $pro[(string) $p->event_id][] = [
                'status' => (string) $p->status,
                'reference' => (string) $p->reference,
                'publishedServiceRequestIds' => is_array($ids) ? array_values(array_map(strval(...), $ids)) : [],
            ];
        }

        $lines = DB::table('accepted_lines')
            ->whereIn('event_id', $eventIds)
            ->whereNull('released_at')
            ->whereNull('booking_id')
            ->orderBy('created_at')->orderBy('id')
            ->get(['event_id', 'service_request_id']);
        foreach ($lines as $l) {
            $book[(string) $l->event_id][] = [
                'serviceRequestId' => (string) $l->service_request_id,
                'status' => 'confirmation_pending',
            ];
        }

        $out = [];
        foreach ($eventIds as $id) {
            $out[$id] = [
                'invitations' => $inv[$id] ?? [],
                'quotations' => $quo[$id] ?? [],
                'proposals' => $pro[$id] ?? [],
                'bookings' => $book[$id] ?? [],
            ];
        }

        return $out;
    }
}
