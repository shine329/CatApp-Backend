<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Partner;

use App\Modules\Audit\Audit;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Domain\QuotationVersionKind;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\ApprovalReset;
use App\Modules\Quotations\Support\OpenBookings;
use App\Modules\Quotations\Support\PartnerScope;
use App\Modules\Quotations\Support\QuotationActivity;
use App\Modules\Quotations\Support\QuotationNotifications;
use App\Modules\Quotations\Support\QuotationRecipients;
use App\Modules\Quotations\Support\QuotationVersions;
use App\Modules\Quotations\Support\ReviewLog;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Shared\Money\Money;
use App\Shared\Money\QuotationCalculator;
use App\Shared\StateMachine\StateMachine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /partner/quotations/{id}/submit` `{reason?}` (mock `partnerSubmit`,
 * spec § 4.3; `idempotent:required`). The saved draft becomes a new
 * immutable version: the first is a `partner_submission`, later ones a
 * `partner_revision` that needs a reason. Resubmitting while `submitted` or
 * `under_review` keeps the status; otherwise the machine moves it to
 * `submitted`. A resubmitted approved quotation loses its approval and
 * pricing. The invitation becomes `quoted`. The draft is kept.
 */
final class SubmitQuotation
{
    public const NOTHING_TO_SUBMIT = 'Nothing to submit — save your quotation first.';

    public const REASON_REQUIRED = 'Describe what changed in this revision.';

    public function __construct(
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, mixed $reason, User $actor): Quotation
    {
        $partner = PartnerScope::partner($actor);
        $reason = is_string($reason) ? trim($reason) : '';

        return DB::transaction(function () use ($id, $reason, $actor, $partner): Quotation {
            $q = PartnerScope::quotation($id, $actor, lock: true);
            $content = $q->draft;
            if ($content === null) {
                throw Errors::conflict(self::NOTHING_TO_SUBMIT);
            }
            $errors = QuotationCalculator::validate($content, BusinessDate::today());
            if ($errors !== []) {
                throw Errors::make(422, implode(' ', $errors), ['quotation' => $errors]);
            }
            /** @var QuotationRequest $inv */
            $inv = QuotationRequest::query()->whereKey($q->quotation_request_id)->lockForUpdate()->firstOrFail();
            SaveDraft::assertRequestOpen($inv);
            $isRevision = $q->current_version > 0;
            if ($isRevision && $reason === '') {
                throw Errors::make(422, self::REASON_REQUIRED, ['reason' => ['Required']]);
            }
            if (OpenBookings::exist($q->id)) {
                throw Errors::conflict(OpenBookings::MESSAGE);
            }

            $from = $q->status;
            if ($from !== QuotationStatus::Submitted && $from !== QuotationStatus::UnderReview) {
                StateMachine::assert(QuotationStatus::ENTITY, $from, QuotationStatus::Submitted);
            }
            if ($from === QuotationStatus::Approved) {
                ApprovalReset::apply($q, $this->tasks, 'Quotation revised by the partner');
            }

            $v = QuotationVersions::append(
                $q,
                $content,
                $isRevision ? QuotationVersionKind::PartnerRevision : QuotationVersionKind::PartnerSubmission,
                $actor,
                $reason !== '' ? $reason : null,
            );
            $q->status = $from === QuotationStatus::UnderReview ? QuotationStatus::UnderReview : QuotationStatus::Submitted;
            $q->submitted_at = Carbon::now();
            $q->revision_request = null;
            $q->save();

            ReviewLog::add($q, $isRevision ? 'revised' : 'submitted', $actor, $reason, $v->version);

            if ($inv->status !== InvitationStatus::Quoted) {
                $inv->status = InvitationStatus::Quoted;
            }
            $inv->responded_at ??= Carbon::now();
            $inv->save();

            /** @var Event $event */
            $event = Event::query()->findOrFail($q->event_id);
            $service = CatalogNames::service($q->service_category_id);
            $total = Money::formatInr($v->total);

            QuotationActivity::partner(
                $event->id,
                'quotation',
                $q->id,
                $isRevision ? "{$partner->business_name} revised {$q->reference} (v{$v->version})" : "{$partner->business_name} submitted {$q->reference}",
                "{$service} · {$total}".($reason !== '' ? " · {$reason}" : ''),
                $actor,
                $partner,
            );
            Audit::record(
                $isRevision ? 'quotation.revised' : 'quotation.submitted',
                $q,
                after: ['version' => $v->version, 'total' => $v->total],
                reason: $reason !== '' ? $reason : null,
                actor: $actor,
                entityLabel: $q->reference,
            );
            Outbox::toUsers(
                QuotationNotifications::QUOTATION_SUBMITTED,
                QuotationRecipients::reviewers($event),
                ($isRevision ? 'Revised' : 'New')." quotation {$q->reference}",
                "{$partner->business_name} · {$service} · {$total}",
                "/app/quotations/{$q->id}",
                "quotation_submitted:{$q->id}:v{$v->version}",
                $actor,
            );

            $this->tasks->complete("revision:{$q->id}");
            $this->tasks->open(
                "review-quote:{$q->id}",
                "Review quotation {$q->reference}",
                "{$partner->business_name} · {$service} (v{$v->version})",
                $event->id,
                ['type' => 'quotation', 'id' => $q->id, 'label' => $q->reference],
                $event->assigned_executive_id,
            );
            $pending = QuotationRequest::query()
                ->where('service_request_id', $q->service_request_id)
                ->whereIn('status', InvitationStatus::openValues())
                ->exists();
            if (! $pending) {
                $this->tasks->complete("followup-partners:{$q->service_request_id}");
            }

            $this->status->refresh($event);

            return $q->refresh();
        });
    }
}
