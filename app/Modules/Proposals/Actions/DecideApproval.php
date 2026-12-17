<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Support\ProposalAccess;
use App\Modules\Proposals\Support\ProposalEffects;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/proposals/{id}/approval` (mock `decideApproval`). Maker-checker
 * (design § 7): the requester can never decide, super admins included
 * (403 here, DB check `proposals_maker_checker` behind it).
 */
final class DecideApproval
{
    public const NOT_PENDING = 'This proposal is not waiting for approval.';

    public const SELF = 'Proposals must be approved by someone other than the requester.';

    public const NOTE_REQUIRED = 'Explain what needs to change.';

    public function __construct(
        private readonly ProposalAccess $access,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, mixed $approve, mixed $note, User $actor): void
    {
        if (! is_bool($approve)) {
            throw Errors::invalid(['approve' => ['Choose approve or return.']]);
        }
        $note = is_string($note) && trim($note) !== '' ? trim($note) : null;
        if ($note !== null && mb_strlen($note) > 2000) {
            throw Errors::invalid(['note' => ['Use at most 2000 characters']]);
        }

        DB::transaction(function () use ($id, $approve, $note, $actor): void {
            [$p, $event] = $this->access->findOrFail($id, $actor, lock: true);
            if ($p->status !== ProposalStatus::PendingApproval) {
                throw Errors::conflict(self::NOT_PENDING);
            }
            if ($p->approval_requested_by_id === $actor->id) {
                throw Errors::make(403, self::SELF);
            }
            if (! $approve && $note === null) {
                throw Errors::invalid(['note' => [self::NOTE_REQUIRED]], self::NOTE_REQUIRED);
            }

            // Direct set (spec § 2.3): pending_approval → approved | draft.
            $p->status = $approve ? ProposalStatus::Approved : ProposalStatus::Draft;
            $p->forceFill([
                'approval_decided_at' => Carbon::now(),
                'approval_decided_by_id' => $actor->id,
                'approval_decision' => $approve ? 'approved' : 'rejected',
                'approval_note' => $note,
            ])->save();

            $this->tasks->complete("approve-proposal:{$p->id}");
            if ($p->approval_requested_by_id !== null) {
                Outbox::toUsers(
                    ProposalEffects::QUOTATION_APPROVED,
                    [$p->approval_requested_by_id],
                    $approve ? "Proposal approved: {$p->reference}" : "Proposal needs changes: {$p->reference}",
                    $note ?? '',
                    "/app/proposals/{$p->id}",
                    "proposal-decision:{$p->id}:{$p->draft_version}:".($approve ? 'true' : 'false'),
                    $actor,
                    ['proposalId' => $p->id, 'eventId' => $event->id],
                );
            }
            EventActivity::record($event->id, 'proposal', $p->id, $approve ? "{$p->reference} approved" : "{$p->reference} returned for changes", $note, ActivityActor::staff($actor));
            Audit::record($approve ? 'proposal.approved' : 'proposal.approval_rejected', $p, reason: $note, entityLabel: $p->reference);
            $this->status->refresh($event);
        });
    }
}
