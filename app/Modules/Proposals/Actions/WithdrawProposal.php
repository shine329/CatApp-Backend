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
use App\Shared\StateMachine\StateMachine;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/proposals/{id}/withdraw` (mock `withdrawProposal`). Withdrawn
 * proposals disappear from the app (decision 8): the activity entry is
 * internal, and a customer who had seen it gets a `supportUpdate`.
 */
final class WithdrawProposal
{
    public const REASON_REQUIRED = 'A reason is required.';

    public function __construct(
        private readonly ProposalAccess $access,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, mixed $reason, User $actor): void
    {
        $reason = is_string($reason) ? trim($reason) : '';
        DB::transaction(function () use ($id, $reason, $actor): void {
            [$p, $event] = $this->access->findOrFail($id, $actor, lock: true);
            if ($reason === '') {
                throw Errors::invalid(['reason' => [self::REASON_REQUIRED]], self::REASON_REQUIRED);
            }
            if (mb_strlen($reason) > 1000) {
                throw Errors::invalid(['reason' => ['Use at most 1000 characters']]);
            }
            StateMachine::assert(ProposalStatus::ENTITY, $p->status, ProposalStatus::Withdrawn);
            $p->status = ProposalStatus::Withdrawn;
            $p->save();

            $this->tasks->complete("followup-proposal:{$p->id}", 'Proposal withdrawn');
            EventActivity::record($event->id, 'proposal', $p->id, "{$p->reference} withdrawn", $reason, ActivityActor::staff($actor));
            if ($p->published_version !== null) {
                Outbox::toCustomer(
                    ProposalEffects::CUSTOMER_SUPPORT_UPDATE,
                    $event->customer_id,
                    'Your proposal was withdrawn',
                    'CatApp will contact you about the next steps.',
                    "/events/{$event->id}",
                    "withdrawn:{$p->id}",
                    ['proposalId' => $p->id, 'eventId' => $event->id],
                );
            }
            Audit::record('proposal.withdrawn', $p, reason: $reason, entityLabel: $p->reference);
            $this->status->refresh($event);
        });
    }
}
