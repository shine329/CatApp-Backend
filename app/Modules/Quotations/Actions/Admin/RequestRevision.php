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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/quotations/{id}/request-revision` `{message, lineComments?}`
 * (mock `requestRevision`, spec § 4.4). Line comments are trimmed, blanks
 * dropped, and must name an item, charge or extra of the latest version.
 * Machine → `revision_requested`; `revision_request` for the partner;
 * completes `review-quote:`, opens `revision:`; outbox to the partner's
 * users; activity; audit `quotation.revision_requested`; recompute.
 */
final class RequestRevision
{
    public const MESSAGE_REQUIRED = 'Tell the partner what to change.';

    public const UNKNOWN_LINE = 'A line comment refers to a line that is not in the latest version.';

    public const COMMENT_TOO_LONG = 'Line comments are limited to 1,000 characters.';

    public function __construct(
        private readonly StaffQuotations $quotations,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, mixed $message, mixed $lineComments, User $actor): void
    {
        DB::transaction(function () use ($id, $message, $lineComments, $actor): void {
            $q = $this->quotations->find($id, $actor, lock: true);
            $message = is_string($message) ? trim($message) : '';
            if ($message === '') {
                throw Errors::make(422, self::MESSAGE_REQUIRED, ['message' => ['Required']]);
            }

            $comments = [];
            foreach (is_array($lineComments) ? $lineComments : [] as $c) {
                $itemId = is_array($c) && is_scalar($c['itemId'] ?? null) ? (string) $c['itemId'] : '';
                $comment = is_array($c) && is_string($c['comment'] ?? null) ? trim($c['comment']) : '';
                if ($comment !== '') {
                    $comments[] = ['itemId' => $itemId, 'comment' => $comment];
                }
            }
            $latest = $q->latestVersion();
            if ($comments !== [] && $latest !== null) {
                $ids = [];
                foreach (['items', 'charges', 'optional', 'complimentary'] as $list) {
                    foreach ((array) ($latest->content[$list] ?? []) as $row) {
                        $ids[(string) ($row['id'] ?? '')] = true;
                    }
                }
                $unknown = array_values(array_map(fn (array $c): string => $c['itemId'], array_filter($comments, fn (array $c): bool => ! isset($ids[$c['itemId']]))));
                if ($unknown !== []) {
                    throw Errors::make(422, self::UNKNOWN_LINE, ['lineComments' => $unknown]);
                }
                foreach ($comments as $c) {
                    if (mb_strlen($c['comment']) > 1000) {
                        throw Errors::make(422, self::COMMENT_TOO_LONG, ['lineComments' => ['Too long']]);
                    }
                }
            }

            StateMachine::assert(QuotationStatus::ENTITY, $q->status, QuotationStatus::RevisionRequested);
            $q->status = QuotationStatus::RevisionRequested;
            $q->revision_request = array_filter([
                'message' => $message,
                'at' => Carbon::now()->toIso8601ZuluString(),
                'byName' => 'CatApp care',
                'lineComments' => $comments !== [] ? $comments : null,
            ], fn ($x) => $x !== null);
            $q->save();

            ReviewLog::add($q, 'revision_requested', $actor, $message, $q->current_version, $comments !== [] ? $comments : null);
            $this->tasks->complete("review-quote:{$q->id}", 'Revision requested');
            $event = $q->event;
            $this->tasks->open(
                "revision:{$q->id}",
                "Follow up partner revision of {$q->reference}",
                $message,
                $event->id,
                ['type' => 'quotation', 'id' => $q->id, 'label' => $q->reference],
                $event->assigned_executive_id,
                dueInHours: 48,
            );
            Outbox::toUsers(
                QuotationNotifications::REVISION_REQUESTED,
                PartnerRecipients::partnerUsers(ServicePartner::query()->findOrFail($q->partner_id)),
                "Revision requested: {$q->reference}",
                $message,
                "/partner/quotations/{$q->id}",
                "revision:{$q->id}:{$q->current_version}",
                $actor,
            );
            QuotationActivity::staff($event->id, 'quotation', $q->id, "Revision requested on {$q->reference}", $message, $actor);
            Audit::record('quotation.revision_requested', $q, reason: $message, actor: $actor, entityLabel: $q->reference);

            $this->status->refresh($event);
        });
    }
}
