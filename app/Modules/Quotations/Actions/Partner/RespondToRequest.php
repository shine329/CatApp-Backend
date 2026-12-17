<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Partner;

use App\Modules\Audit\Audit;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Support\PartnerScope;
use App\Modules\Quotations\Support\QuotationActivity;
use App\Modules\Quotations\Support\QuotationNotifications;
use App\Modules\Quotations\Support\QuotationRecipients;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Shared\StateMachine\StateMachine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /partner/requests/{id}/respond` (mock `partnerRespond`, spec § 4.3):
 * `{kind: accept}` | `{kind: decline, reason}` | `{kind: clarify, question}`.
 * The machine is checked first (409), then the text (422). A question opens
 * `partner-question:{invId}` for the executive. Activity, outbox to the
 * primary reviewers, audit `invitation.responded`, recompute.
 */
final class RespondToRequest
{
    public const DECLINE_REASON = 'Tell CatApp why you are declining.';

    public const QUESTION = 'Type your question.';

    public function __construct(
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    /** @param array<string, mixed> $body */
    public function __invoke(string $id, array $body, User $actor): void
    {
        $partner = PartnerScope::partner($actor);
        $kind = $body['kind'] ?? null;
        $to = match ($kind) {
            'accept' => InvitationStatus::Accepted,
            'decline' => InvitationStatus::Declined,
            'clarify' => InvitationStatus::ClarificationRequested,
            default => throw Errors::invalid(['kind' => ['Choose accept, decline or clarify.']]),
        };
        $text = trim(is_string($body[$kind === 'decline' ? 'reason' : 'question'] ?? null) ? (string) $body[$kind === 'decline' ? 'reason' : 'question'] : '');

        DB::transaction(function () use ($id, $actor, $partner, $kind, $to, $text): void {
            $inv = PartnerScope::invitation($id, $actor, lock: true);
            StateMachine::assert(InvitationStatus::ENTITY, $inv->status, $to);
            if ($kind === 'decline' && $text === '') {
                throw Errors::make(422, self::DECLINE_REASON, ['reason' => ['Required']]);
            }
            if ($kind === 'clarify' && $text === '') {
                throw Errors::make(422, self::QUESTION, ['question' => ['Required']]);
            }

            /** @var Event $event */
            $event = Event::query()->findOrFail($inv->event_id);
            $before = $inv->status->value;
            $inv->status = $to;
            $inv->responded_at ??= Carbon::now();
            if ($kind === 'decline') {
                $inv->decline_reason = $text;
            }
            if ($kind === 'clarify') {
                $inv->clarification_question = $text;
                $inv->clarification_answer = null;
            }
            $inv->save();

            if ($kind === 'clarify') {
                $this->tasks->open(
                    "partner-question:{$inv->id}",
                    "Answer {$partner->business_name}'s question",
                    $text,
                    $event->id,
                    ['type' => 'quotation_request', 'id' => $inv->id, 'label' => $partner->reference],
                    $event->assigned_executive_id,
                    Priority::High,
                    8,
                );
            }

            $label = match ($kind) {
                'accept' => 'accepted the quotation request',
                'decline' => "declined: {$text}",
                default => "asked: {$text}",
            };
            QuotationActivity::partner($event->id, 'invitation', $inv->id, "{$partner->business_name} {$label}", null, $actor, $partner);

            $service = CatalogNames::service(
                (string) DB::table('service_requests')->where('id', $inv->service_request_id)->value('service_category_id'),
            );
            $verb = match ($kind) {
                'accept' => 'accepted',
                'decline' => 'declined',
                default => 'has a question',
            };
            Outbox::toUsers(
                QuotationNotifications::PARTNER_RESPONSE,
                QuotationRecipients::primaryReviewers($event),
                "{$partner->business_name} {$verb}",
                ($event->reference ?? '')." · {$service}",
                "/app/events/{$event->id}",
                "partner_response:{$inv->id}:{$to->value}",
                $actor,
            );

            Audit::record(
                'invitation.responded',
                $inv,
                before: ['status' => $before],
                after: ['status' => $to->value],
                reason: $text !== '' ? $text : null,
                actor: $actor,
                entityLabel: $partner->reference,
            );

            $this->status->refresh($event);
        });
    }
}
