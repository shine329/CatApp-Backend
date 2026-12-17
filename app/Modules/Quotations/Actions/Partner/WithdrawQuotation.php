<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Partner;

use App\Modules\Audit\Audit;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Support\OpenBookings;
use App\Modules\Quotations\Support\PartnerScope;
use App\Modules\Quotations\Support\QuotationActivity;
use App\Modules\Quotations\Support\QuotationNotifications;
use App\Modules\Quotations\Support\QuotationRecipients;
use App\Modules\Quotations\Support\ReviewLog;
use App\Shared\StateMachine\StateMachine;
use Illuminate\Support\Facades\DB;

/**
 * `POST /partner/quotations/{id}/withdraw` `{reason}` (mock
 * `partnerWithdraw`, spec § 4.3): reason required (422); part of a live
 * acceptance → 409; machine → `withdrawn`; review log; completes
 * `review-quote:{id}`; activity, audit `quotation.withdrawn`, outbox to the
 * primary reviewers; recompute.
 */
final class WithdrawQuotation
{
    public const REASON_REQUIRED = 'A reason is required.';

    public function __construct(
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, mixed $reason, User $actor): void
    {
        $partner = PartnerScope::partner($actor);
        $reason = is_string($reason) ? trim($reason) : '';

        DB::transaction(function () use ($id, $reason, $actor, $partner): void {
            $q = PartnerScope::quotation($id, $actor, lock: true);
            if ($reason === '') {
                throw Errors::make(422, self::REASON_REQUIRED, ['reason' => ['Required']]);
            }
            if (OpenBookings::exist($q->id)) {
                throw Errors::conflict(OpenBookings::MESSAGE);
            }
            StateMachine::assert(QuotationStatus::ENTITY, $q->status, QuotationStatus::Withdrawn);
            $q->status = QuotationStatus::Withdrawn;
            $q->save();

            ReviewLog::add($q, 'withdrawn', $actor, $reason);
            $this->tasks->complete("review-quote:{$q->id}", 'Withdrawn by partner');

            /** @var Event $event */
            $event = Event::query()->findOrFail($q->event_id);
            QuotationActivity::partner($event->id, 'quotation', $q->id, "{$q->reference} withdrawn by partner", $reason, $actor, $partner);
            Audit::record('quotation.withdrawn', $q, reason: $reason, actor: $actor, entityLabel: $q->reference);
            Outbox::toUsers(
                QuotationNotifications::PARTNER_RESPONSE,
                QuotationRecipients::primaryReviewers($event),
                "Quotation withdrawn: {$q->reference}",
                $reason,
                "/app/quotations/{$q->id}",
                "withdrawn:{$q->id}",
                $actor,
            );

            $this->status->refresh($event);
        });
    }
}
