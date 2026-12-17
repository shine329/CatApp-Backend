<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerRecipients;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Support\QuotationActivity;
use App\Modules\Quotations\Support\QuotationNotifications;
use App\Modules\Quotations\Support\ReviewLog;
use App\Modules\Quotations\Support\StaffQuotations;
use App\Shared\StateMachine\StateMachine;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/quotations/{id}/reject` `{reason}` (mock `rejectQuotation`,
 * spec § 4.4): reason required; machine → `rejected`; review log; completes
 * `review-quote:`; outbox to the partner's users; activity; audit; recompute.
 */
final class RejectQuotation
{
    public const REASON_REQUIRED = 'A reason is required.';

    public function __construct(
        private readonly StaffQuotations $quotations,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, mixed $reason, User $actor): void
    {
        DB::transaction(function () use ($id, $reason, $actor): void {
            $q = $this->quotations->find($id, $actor, lock: true);
            $reason = is_string($reason) ? trim($reason) : '';
            if ($reason === '') {
                throw Errors::make(422, self::REASON_REQUIRED, ['reason' => ['Required']]);
            }
            StateMachine::assert(QuotationStatus::ENTITY, $q->status, QuotationStatus::Rejected);
            $q->status = QuotationStatus::Rejected;
            $q->save();

            ReviewLog::add($q, 'rejected', $actor, $reason, $q->current_version);
            $this->tasks->complete("review-quote:{$q->id}", 'Rejected');
            Outbox::toUsers(
                QuotationNotifications::PARTNER_RESPONSE,
                PartnerRecipients::partnerUsers(ServicePartner::query()->findOrFail($q->partner_id)),
                "Quotation not selected: {$q->reference}",
                'Thank you — CatApp will not take this quotation forward.',
                "/partner/quotations/{$q->id}",
                "rejected:{$q->id}",
                $actor,
            );
            QuotationActivity::staff($q->event_id, 'quotation', $q->id, "{$q->reference} rejected", $reason, $actor);
            Audit::record('quotation.rejected', $q, reason: $reason, actor: $actor, entityLabel: $q->reference);

            $this->status->refresh($q->event);
        });
    }
}
