<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Http\Admin\ProposalPresenter;
use App\Modules\Proposals\Models\CustomerDecision;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Queries\ProposalList;

/**
 * Console `ProposalSummary[]` and `CustomerDecision[]` for the event
 * workspace (M2 spec § 7.6). Frozen signatures (spec § 11.2). The caller has
 * already checked that the viewer can see the event.
 */
final class ProposalSummaries
{
    /** @return list<array<string, mixed>> newest first */
    public static function forEvent(string $eventId, User $viewer): array
    {
        $proposals = Proposal::query()->where('event_id', $eventId)
            ->orderByDesc('updated_at')->orderByDesc('id')->get()->all();

        return ProposalList::summaries(array_values($proposals));
    }

    /** @return list<array<string, mixed>> oldest first */
    public static function decisionsForEvent(string $eventId): array
    {
        return array_values(CustomerDecision::query()->where('event_id', $eventId)
            ->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (CustomerDecision $d): array => ProposalPresenter::decision($d))->all());
    }
}
