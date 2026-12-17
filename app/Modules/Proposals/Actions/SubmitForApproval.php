<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\PermissionHolders;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Http\Admin\ProposalPresenter;
use App\Modules\Proposals\Support\ProposalAccess;
use App\Modules\Proposals\Support\ProposalEffects;
use App\Modules\Proposals\Support\ProposalFacts;
use App\Shared\Money\ProposalCalculator;
use App\Shared\StateMachine\StateMachine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/proposals/{id}/submit-for-approval` (mock `submitForApproval`).
 * Full validation first; below the threshold the proposal is approved
 * automatically (no checker, decision `auto_approved`), above it waits for a
 * second person (`approve-proposal` task + notification).
 */
final class SubmitForApproval
{
    public function __construct(
        private readonly ProposalAccess $access,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, User $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            [$p, $event] = $this->access->findOrFail($id, $actor, lock: true);
            $errors = ProposalFacts::errors($p->draft);
            if ($errors !== []) {
                throw Errors::make(422, implode(' ', $errors), ['proposal' => $errors]);
            }

            $now = Carbon::now();
            $threshold = (int) config('catapp.sourcing.proposal.approval_threshold');
            if (! ProposalCalculator::needsApproval($p->draft, $threshold)) {
                StateMachine::assert(ProposalStatus::ENTITY, $p->status, ProposalStatus::Approved);
                $p->status = ProposalStatus::Approved;
                $p->forceFill([
                    'approval_requested_at' => $now,
                    'approval_requested_by_id' => $actor->id,
                    'approval_decided_at' => $now,
                    'approval_decided_by_id' => null,
                    'approval_decision' => 'auto_approved',
                    'approval_note' => ProposalPresenter::AUTO_APPROVAL_NOTE,
                ])->save();
                EventActivity::record($event->id, 'proposal', $p->id, "{$p->reference} ready to publish", 'Below the approval threshold', ActivityActor::staff($actor));
            } else {
                StateMachine::assert(ProposalStatus::ENTITY, $p->status, ProposalStatus::PendingApproval);
                $p->status = ProposalStatus::PendingApproval;
                $p->forceFill([
                    'approval_requested_at' => $now,
                    'approval_requested_by_id' => $actor->id,
                    'approval_decided_at' => null,
                    'approval_decided_by_id' => null,
                    'approval_decision' => null,
                    'approval_note' => null,
                ])->save();

                Outbox::toUsers(
                    ProposalEffects::QUOTATION_SUBMITTED,
                    PermissionHolders::activeInternalUserIds('proposals.approve'),
                    "Proposal to approve: {$p->reference}",
                    (string) ($p->draft['title'] ?? ''),
                    "/app/proposals/{$p->id}",
                    "proposal-approval:{$p->id}:v{$p->draft_version}",
                    $actor,
                    ['proposalId' => $p->id, 'eventId' => $event->id],
                );
                $this->tasks->open(
                    "approve-proposal:{$p->id}",
                    "Approve proposal {$p->reference}",
                    eventId: $event->id,
                    related: ['type' => 'proposal', 'id' => $p->id, 'label' => $p->reference],
                    assigneeId: ProposalEffects::approver('proposals.approve', $actor->id),
                    priority: Priority::High,
                    dueInHours: 8,
                );
                EventActivity::record($event->id, 'proposal', $p->id, "{$p->reference} submitted for approval", null, ActivityActor::staff($actor));
            }

            Audit::record('proposal.submitted_for_approval', $p, after: ['status' => $p->status->value], entityLabel: $p->reference);
            $this->status->refresh($event);
        });
    }
}
