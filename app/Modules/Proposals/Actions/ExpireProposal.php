<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Models\ProposalVersion;
use Illuminate\Support\Facades\DB;

/**
 * Expires a live proposal whose published version is past its validity (end
 * of the IST day; spec § 7.5, design § 7). Used by `proposals:expire` and
 * on read before any decision (spec § 4.6 step 0). Runs in its own
 * transaction so the expiry is committed even when the caller then fails.
 */
final class ExpireProposal
{
    public function __construct(private readonly EventStatusRefresher $status) {}

    /** True when a live proposal is past validity (cheap check, no lock). */
    public static function isDue(Proposal $p, ?string $today = null): bool
    {
        if (! $p->status->isLive() || $p->published_version === null) {
            return false;
        }
        $validUntil = ProposalVersion::query()->where('proposal_id', $p->id)->where('version', $p->published_version)->value('valid_until');

        return $validUntil !== null && substr((string) $validUntil, 0, 10) < ($today ?? BusinessDate::today());
    }

    /** Expires the proposal when due; returns whether it did. */
    public function ifDue(string $proposalId, ?string $today = null): bool
    {
        return DB::transaction(function () use ($proposalId, $today): bool {
            $p = Proposal::query()->whereKey($proposalId)->lockForUpdate()->first();
            if ($p === null || ! self::isDue($p, $today)) {
                return false;
            }
            // Direct set (spec § 2.3: expiry job bypasses the machine).
            $p->status = ProposalStatus::Expired;
            $p->save();
            Audit::record('proposal.expired', $p, after: ['version' => $p->published_version], entityLabel: $p->reference);
            $event = Event::query()->find($p->event_id);
            if ($event !== null) {
                $this->status->refresh($event);
            }

            return true;
        });
    }
}
