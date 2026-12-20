<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\App;

use App\Modules\Audit\Audit;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Actions\Admin\CancelEvent;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Http\App\AppEventPresenter;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AppEventAccess;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventAttachments;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Support\PermissionHolders;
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
            $customer = $this->access->owner($account);
            if (CancelEvent::openBookings($event->id) === 0) {
                // Nothing booked: the event is cancelled now (spec § 6.6); open
                // invitations are withdrawn and accepted lines released (M2 § 7.6).
                $this->cancel->byCustomer($event, $reason, $customer);

                return;
            }
            $this->requestWithBookings($event, $reason, $customer, $account);
        });
    }

    /**
     * Event cancellation asked for while bookings are active (M3, digest
     * § 10.3, mobile mock `requestEventCancellation`): no booking changes;
     * staff review the bookings and their terms with the customer. Opens task
     * `event-cancellation:{eventId}` "Customer asked to cancel {event}" (the
     * executive, else the first `events.cancel` holder; high, 24 h), records
     * customer-visible activity "Event cancellation requested" (the reason),
     * audits `event.cancellation_requested` and notifies the executive and
     * `events.assign` holders. The event's `statusMessage` becomes
     * "Cancellation requested. CatApp will review your bookings and the
     * applicable terms with you." while the task is open. Asking again while
     * it is open changes nothing.
     */
    private function requestWithBookings(Event $event, string $reason, Customer $customer, CustomerAccount $account): void
    {
        $key = AppEventPresenter::CANCELLATION_TASK.$event->id;
        if (AppEventPresenter::cancellationRequested($event->id)) {
            return;
        }

        $assignee = $event->assigned_executive_id ?? PermissionHolders::activeInternalUserIds('events.cancel')[0] ?? null;
        app(AutoTasks::class)->open(
            $key,
            mb_substr("Customer asked to cancel {$event->label()}", 0, 255),
            $reason,
            $event->id,
            ['type' => 'event', 'id' => $event->id, 'label' => $event->reference],
            $assignee,
            Priority::High,
            24,
        );
        $event->last_activity_at = Carbon::now();
        $event->save();
        EventActivity::record($event->id, 'event', $event->id, 'Event cancellation requested', $reason, ActivityActor::customer($customer), internal: false);
        $audit = Audit::record('event.cancellation_requested', $event, after: ['reason' => $reason, 'openBookings' => CancelEvent::openBookings($event->id)], actor: $account, entityLabel: $event->label());

        $recipients = PermissionHolders::activeInternalUserIds('events.assign');
        if ($event->assigned_executive_id !== null) {
            array_unshift($recipients, $event->assigned_executive_id);
        }
        Outbox::toUsers(
            Outbox::EVENT_CANCELLATION_REQUESTED,
            array_values(array_unique($recipients)),
            "Customer asked to cancel {$event->label()}",
            $reason,
            "/app/events/{$event->id}",
            "customer-cancel-request:{$event->id}:{$audit->id}",
            null,
            ['eventId' => $event->id],
        );
    }
}
