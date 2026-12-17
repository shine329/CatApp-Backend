<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Support\InvitationAccess;
use App\Modules\Sourcing\Support\SourcingOutbox;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/invitations/{id}/answer` `{answer}` (mock
 * `answerPartnerQuestion`, M2 spec § 4.2): no open question → 409; blank →
 * 422 (addition). Stores the answer and moves the invitation back to
 * `viewed` (direct, as the mock); outbox `partner_response` to the partner;
 * internal activity; completes `partner-question:{id}`; audit
 * `invitation.answered`.
 */
final class AnswerPartnerQuestion
{
    public const NO_QUESTION = 'There is no open question from this partner.';

    public const BLANK = 'Type your answer.';

    public function __construct(
        private readonly InvitationAccess $access,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, mixed $answer, User $actor): void
    {
        $this->access->findOrFail($id, $actor);

        DB::transaction(function () use ($id, $answer, $actor): void {
            [$inv, $event] = $this->access->findOrFail($id, $actor, lock: true);
            if ($inv->status !== InvitationStatus::ClarificationRequested) {
                throw Errors::conflict(self::NO_QUESTION);
            }
            $answer = WithdrawInvitation::text($answer, 'answer', self::BLANK, 2000);

            $inv->clarification_answer = $answer;
            $inv->status = InvitationStatus::Viewed;
            $inv->save();

            $audit = Audit::record('invitation.answered', $inv, after: ['answer' => $answer], entityLabel: InvitationAccess::partnerReference($inv->partner_id));
            Outbox::toUsers(
                SourcingOutbox::PARTNER_RESPONSE,
                InvitationAccess::partnerUsers($inv->partner_id),
                'CatApp answered your question',
                $answer,
                "/partner/requests/{$inv->id}",
                "answer:{$inv->id}:{$audit->id}",
                $actor,
                ['invitationId' => $inv->id],
            );
            EventActivity::record($event->id, 'invitation', $inv->id, 'Answered partner question', $answer, ActivityActor::staff($actor));
            $this->tasks->complete("partner-question:{$inv->id}");

            $this->status->refresh($event);
        });
    }
}
