<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Models\ProposalVersion;
use App\Modules\Proposals\Support\ProposalAccess;
use App\Modules\Proposals\Support\ProposalEffects;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/proposals/{id}/revise` (mock `reviseProposal`): starts the
 * next draft from the published version (else the draft). The published
 * version stays an immutable snapshot; the app shows it as
 * `changes_requested` until the new version is published (decision 7).
 */
final class ReviseProposal
{
    public const REVISABLE = ['published', 'viewed', 'clarification_requested', 'modification_requested', 'declined', 'expired'];

    public function __construct(
        private readonly ProposalAccess $access,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, User $actor): Proposal
    {
        return DB::transaction(function () use ($id, $actor): Proposal {
            [$p, $event] = $this->access->findOrFail($id, $actor, lock: true);
            if (! in_array($p->status->value, self::REVISABLE, true)) {
                throw Errors::conflict('A '.str_replace('_', ' ', $p->status->value).' proposal cannot be revised.');
            }

            $base = $p->publishedVersion()->content ?? $p->draft;
            $count = ProposalVersion::query()->where('proposal_id', $p->id)->count();
            unset($base['publishedAt'], $base['publishedById']);
            $number = $count + 1;
            $p->draft = [
                ...$base,
                'version' => $number,
                'createdById' => $actor->id,
                'createdByName' => $actor->name,
                'createdAt' => Carbon::now()->toIso8601ZuluString(),
                'changeSummary' => '',
            ];
            $p->draft_version = $number;
            // Direct set (spec § 2.3): revise bypasses the machine.
            $p->status = ProposalStatus::Draft;
            $p->forceFill([
                'approval_requested_at' => null,
                'approval_requested_by_id' => null,
                'approval_decided_at' => null,
                'approval_decided_by_id' => null,
                'approval_decision' => null,
                'approval_note' => null,
            ])->save();

            ProposalEffects::completeByPrefix("proposal-request:{$p->id}:", 'Proposal revised');
            EventActivity::record($event->id, 'proposal', $p->id, "{$p->reference} revision v{$number} started", "Published v{$p->published_version} is kept as an immutable snapshot.", ActivityActor::staff($actor));
            Audit::record('proposal.revision_started', $p, after: ['version' => $number], entityLabel: $p->reference);
            $this->status->refresh($event);

            return $p;
        });
    }
}
