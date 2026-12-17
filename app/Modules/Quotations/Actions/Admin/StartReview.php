<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Support\ReviewLog;
use App\Modules\Quotations\Support\StaffQuotations;
use App\Shared\StateMachine\StateMachine;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/quotations/{id}/review` (mock `startReview`, spec § 4.4):
 * already `under_review` → no-op; machine → `under_review`; review log
 * `review_started`; audit `quotation.review_started`; recompute.
 */
final class StartReview
{
    public function __construct(
        private readonly StaffQuotations $quotations,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, User $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $q = $this->quotations->find($id, $actor, lock: true);
            if ($q->status === QuotationStatus::UnderReview) {
                return;
            }
            StateMachine::assert(QuotationStatus::ENTITY, $q->status, QuotationStatus::UnderReview);
            $q->status = QuotationStatus::UnderReview;
            $q->save();

            ReviewLog::add($q, 'review_started', $actor);
            Audit::record('quotation.review_started', $q, actor: $actor, entityLabel: $q->reference);

            $this->status->refresh($q->event);
        });
    }
}
