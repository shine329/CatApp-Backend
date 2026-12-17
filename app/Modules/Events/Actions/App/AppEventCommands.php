<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\App;

use App\Modules\Audit\Audit;
use App\Modules\Events\Actions\Admin\CancelEvent;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AppEventAccess;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventAttachments;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\CustomerAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The smaller `/app` event commands (spec § 6.6): attachments, alternative
 * dates and the cancellation request.
 */
final class AppEventCommands
{
    public const CLOSED = 'This event is closed or cancelled.';

    public const NOT_CANCELLABLE = 'This event can no longer be cancelled.';

    public const DRAFT_CANCEL = 'Drafts are deleted, not cancelled.';

    public const ATTACHMENT_NOT_FOUND = 'Attachment not found.';

    public function __construct(
        private readonly AppEventAccess $access,
        private readonly CancelEvent $cancel,
    ) {}

    /** `POST /app/events/{id}/attachments` `{attachmentIds[]}`. */
    public function addAttachments(CustomerAccount $account, string $id, mixed $attachmentIds): Event
    {
        if (! is_array($attachmentIds) || ! array_is_list($attachmentIds) || $attachmentIds === []) {
            throw Errors::invalid(['attachments' => ['Choose at least one file.']], 'Choose at least one file.');
        }
        [$links, $error] = AppDraftInput::attachments($attachmentIds, $account);
        if ($error !== null) {
            throw Errors::invalid(['attachments' => [$error]], $error);
        }

        return DB::transaction(function () use ($account, $id, $links): Event {
            $event = $this->access->findOrFail($account, $id, lock: true);
            if (! $event->isOpen()) {
                throw Errors::conflict(self::CLOSED);
            }
            $customer = $this->access->owner($account);
            $new = array_values(array_filter($links, fn (array $l): bool => ! EventAttachments::isLinked($event->id, $l['attachment']->id)));
            if (EventAttachments::count($event->id) + count($new) > EventAttachments::MAX_PER_EVENT) {
                throw Errors::invalid(['attachments' => ['Attach at most 30 files.']], 'Attach at most 30 files.');
            }
            if ($new === []) {
                return $event;
            }
            foreach ($new as $l) {
                EventAttachments::link($event->id, $l['attachment']->id, 'customer', $customer->id, $l['serviceCategoryId']);
            }
            $event->touch();
            if (! $event->is_draft) {
                $n = count($new);
                EventActivity::record($event->id, 'document', $event->id, 'Attachments added', "{$n} file(s)", ActivityActor::customer($customer), internal: false);
            }

            return $event->refresh();
        });
    }

    /** `DELETE /app/events/{id}/attachments/{attachmentId}`: only links the customer added (else 404). */
    public function removeAttachment(CustomerAccount $account, string $id, string $attachmentId): Event
    {
        return DB::transaction(function () use ($account, $id, $attachmentId): Event {
            $event = $this->access->findOrFail($account, $id, lock: true);
            if (! $event->isOpen()) {
                throw Errors::conflict(self::CLOSED);
            }
            $deleted = DB::table('event_attachments')
                ->where('event_id', $event->id)
                ->where('attachment_id', $attachmentId)
                ->where('added_by_type', 'customer')
                ->delete();
            if ($deleted === 0) {
                throw new HttpException(404, self::ATTACHMENT_NOT_FOUND);
            }
            $event->touch();

            return $event->refresh();
        });
    }

    /** `POST /app/events/{id}/alternative-dates` `{dates[], note?}`. */
    public function alternativeDates(CustomerAccount $account, string $id, mixed $dates, mixed $note): void
    {
        if (! is_array($dates) || ! array_is_list($dates) || $dates === [] || count($dates) > 10) {
            throw Errors::invalid(['dates' => ['Share between 1 and 10 dates.']], 'Share between 1 and 10 dates.');
        }
        $today = BusinessDate::today();
        foreach ($dates as $d) {
            if (! BusinessDate::isIsoDate($d)) {
                throw Errors::invalid(['dates' => ['Choose valid dates.']], 'Choose valid dates.');
            }
            if ($d < $today) {
                throw Errors::invalid(['dates' => ['Dates cannot be in the past.']], 'Dates cannot be in the past.');
            }
        }
        /** @var list<string> $dates */
        $dates = array_values(array_unique($dates));
        sort($dates);
        $note = is_string($note) ? trim($note) : '';
        if (mb_strlen($note) > 1000) {
            throw Errors::invalid(['note' => ['Use at most 1000 characters.']]);
        }

        DB::transaction(function () use ($account, $id, $dates, $note): void {
            $event = $this->access->findOrFail($account, $id, lock: true);
            if (! $event->isOpen()) {
                throw Errors::conflict(self::CLOSED);
            }
            $customer = $this->access->owner($account);

            $event->alternative_dates = $dates;
            $event->date_flexible = true;
            $event->last_activity_at = Carbon::now();
            $event->save();

            $list = implode(', ', $dates);
            $detail = $note !== '' ? "{$list} — {$note}" : $list;
            EventActivity::record($event->id, 'event', $event->id, 'Alternative dates shared', $detail, ActivityActor::customer($customer), internal: false);
            $audit = Audit::record('event.alternative_dates_shared', $event, after: ['dates' => $dates, 'note' => $note], actor: $account, entityLabel: $event->label());

            if (! $event->is_draft && $event->assigned_executive_id !== null) {
                Outbox::toUsers(
                    Outbox::EVENT_ALTERNATIVE_DATES,
                    [$event->assigned_executive_id],
                    "Alternative dates for {$event->label()}",
                    $detail,
                    "/app/events/{$event->id}",
                    "alt-dates:{$event->id}:{$audit->id}",
                    null,
                    ['eventId' => $event->id],
                );
            }
        });
    }

    /** `POST /app/events/{id}/cancellation-request` `{reason}`. */
    public function requestCancellation(CustomerAccount $account, string $id, mixed $reason): void
    {
        $reason = CancelEvent::reason($reason);

        DB::transaction(function () use ($account, $id, $reason): void {
            $event = $this->access->findOrFail($account, $id, lock: true);
            if ($event->is_draft) {
                throw Errors::conflict(self::DRAFT_CANCEL);
            }
            if (! $event->isOpen()) {
                throw Errors::conflict(self::NOT_CANCELLABLE);
            }
            // No bookings exist before M3, so the event is cancelled now (spec § 6.6):
            // open invitations are withdrawn and accepted lines released (M2 § 7.6).
            $this->cancel->byCustomer($event, $reason, $this->access->owner($account));
        });
    }
}
