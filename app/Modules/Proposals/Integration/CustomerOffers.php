<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Integration;

use App\Modules\Proposals\Domain\ProposalStatus;
use Illuminate\Support\Facades\DB;

/**
 * What the app's event views need from proposals (M2 spec § 7.6), read by
 * the Events `AppEventPresenter`. Frozen signatures (spec § 11.2).
 */
final class CustomerOffers
{
    /** Packages the customer can respond to now (LIVE proposals with `validUntil ≥ $today`). */
    public static function availableOptionCount(string $eventId, string $today): int
    {
        $snapshots = DB::table('proposals as p')
            ->join('proposal_versions as v', function ($join): void {
                $join->on('v.proposal_id', '=', 'p.id')->on('v.version', '=', 'p.published_version');
            })
            ->where('p.event_id', $eventId)
            ->whereIn('p.status', ProposalStatus::liveValues())
            ->where('v.valid_until', '>=', $today)
            ->pluck('v.customer_snapshot');

        $count = 0;
        foreach ($snapshots as $json) {
            $snapshot = is_string($json) ? json_decode($json, true) : null;
            $count += is_array($snapshot) && is_array($snapshot['packages'] ?? null) ? count($snapshot['packages']) : 0;
        }

        return $count;
    }

    /** @return array<string, array{proposalId: string, title: string}> service request id => its unreleased acceptance */
    public static function acceptedByServiceRequest(string $eventId): array
    {
        $rows = DB::table('accepted_lines as a')
            ->join('proposal_versions as v', function ($join): void {
                $join->on('v.proposal_id', '=', 'a.proposal_id')->on('v.version', '=', 'a.proposal_version');
            })
            ->where('a.event_id', $eventId)
            ->whereNull('a.released_at')
            ->select(['a.service_request_id', 'a.proposal_id', 'v.customer_snapshot'])
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $snapshot = is_string($r->customer_snapshot) ? json_decode($r->customer_snapshot, true) : null;
            $out[(string) $r->service_request_id] = [
                'proposalId' => (string) $r->proposal_id,
                'title' => is_array($snapshot) ? (string) ($snapshot['title'] ?? '') : '',
            ];
        }

        return $out;
    }
}
