<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerRecipients;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Domain\QuotationVersionKind;
use App\Modules\Quotations\Support\ApprovalReset;
use App\Modules\Quotations\Support\QuotationActivity;
use App\Modules\Quotations\Support\QuotationContentInput;
use App\Modules\Quotations\Support\QuotationNotifications;
use App\Modules\Quotations\Support\QuotationVersions;
use App\Modules\Quotations\Support\ReviewLog;
use App\Modules\Quotations\Support\StaffQuotations;
use App\Shared\Money\Money;
use App\Shared\Money\QuotationCalculator;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/quotations/{id}/negotiated-versions` `{content, reason,
 * partnerAgreed}` (mock `createNegotiatedVersion`, spec § 4.4): staff record
 * terms agreed with the partner as a new `negotiated` version. Reason
 * required; content must pass the submission rules; only from `submitted,
 * under_review, approved, revision_requested`. The quotation goes to
 * `under_review`; an approved quotation loses its approval and pricing
 * (addition, as a partner resubmission).
 */
final class RecordNegotiatedVersion
{
    public const REASON_REQUIRED = 'Record what was negotiated.';

    private const ALLOWED = [QuotationStatus::Submitted, QuotationStatus::UnderReview, QuotationStatus::Approved, QuotationStatus::RevisionRequested];

    public function __construct(
        private readonly StaffQuotations $quotations,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, mixed $content, mixed $reason, mixed $partnerAgreed, User $actor): void
    {
        DB::transaction(function () use ($id, $content, $reason, $partnerAgreed, $actor): void {
            $q = $this->quotations->find($id, $actor, lock: true);
            $reason = is_string($reason) ? trim($reason) : '';
            if ($reason === '') {
                throw Errors::make(422, self::REASON_REQUIRED, ['reason' => ['Required']]);
            }
            if ($partnerAgreed !== null && ! is_bool($partnerAgreed)) {
                throw Errors::invalid(['partnerAgreed' => ['Must be true or false.']]);
            }
            $agreed = $partnerAgreed === true;
            $content = QuotationContentInput::normalize($content, 'content.');
            $errors = QuotationCalculator::validate($content, BusinessDate::today());
            if ($errors !== []) {
                throw Errors::make(422, implode(' ', $errors), ['content' => $errors]);
            }
            if (! in_array($q->status, self::ALLOWED, true)) {
                throw Errors::conflict("A {$q->status->value} quotation cannot be negotiated.");
            }

            if ($q->status === QuotationStatus::Approved) {
                ApprovalReset::apply($q, $this->tasks, 'Negotiated version recorded');
            }
            $v = QuotationVersions::append($q, $content, QuotationVersionKind::Negotiated, $actor, $reason, $agreed);
            $q->status = QuotationStatus::UnderReview;
            $q->save();

            $agreement = $agreed ? ' (partner agreed)' : ' (awaiting partner agreement)';
            ReviewLog::add($q, 'negotiation_note', $actor, "Negotiated version v{$v->version}: {$reason}{$agreement}", $v->version);
            Audit::record(
                'quotation.negotiated_version',
                $q,
                after: ['version' => $v->version, 'total' => $v->total, 'partnerAgreed' => $agreed],
                reason: $reason,
                actor: $actor,
                entityLabel: $q->reference,
            );
            QuotationActivity::staff($q->event_id, 'quotation', $q->id, "Negotiated version v{$v->version} recorded for {$q->reference}", Money::formatInr($v->total)." — {$reason}", $actor);
            Outbox::toUsers(
                QuotationNotifications::REVISION_REQUESTED,
                PartnerRecipients::partnerUsers(ServicePartner::query()->findOrFail($q->partner_id)),
                "Negotiated terms recorded: {$q->reference}",
                "CatApp recorded v{$v->version}: {$reason}",
                "/partner/quotations/{$q->id}",
                "negotiated:{$q->id}:v{$v->version}",
                $actor,
            );

            $this->status->refresh($q->event);
        });
    }
}
