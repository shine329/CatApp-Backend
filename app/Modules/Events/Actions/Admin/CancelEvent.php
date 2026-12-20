<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\PermissionHolders;
use App\Modules\Proposals\Actions\ReleaseAcceptedLines;
use App\Modules\Sourcing\Integration\InvitationLifecycle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Event cancellation (mock `cancelEvent`, spec § 6.5 and § 6.6):
 *
 *   - staff: `POST /admin/events/{id}/cancel` (`events.cancel`);
 *   - customer: the immediate branch of `POST /app/events/{id}/cancellation-request`
 *     (no active bookings).
 *
 * Reason required (422); already closed or cancelled → 409 (addition); bookings
 * (not cancelled or completed) → 409. Sets `cancelled_at`, reason
 * and who cancelled; open tasks of the event are cancelled; open invitations
 * are withdrawn without notifying partners and unreleased accepted lines are
 * released ("Event cancelled", M2 spec § 7.6, decision 13); audit
 * `event.cancelled`; customer-visible activity "Event cancelled"; outbox
 * `supportUpdate` to the customer (decision 20); for a customer cancellation
 * also `event_cancellation_requested` to the executive and `events.assign`
 * holders (decision 16).
 */
final class CancelEvent
{
    public const REASON_REQUIRED = 'A reason is required.';

    public const ALREADY = 'This event is already closed or cancelled.';

    public const RELEASED = 'Event cancelled';

    public const OPEN_BOOKINGS = 'Cancel or complete the event’s bookings first (Bookings tab).';

    public function __construct(
        private readonly EventVisibility $visibility,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function byStaff(string $id, mixed $reason, User $actor): void
    {
        $reason = self::reason($reason);
        DB::transaction(function () use ($id, $reason, $actor): void {
            $event = $this->visibility->findOrFail($id, $actor, lock: true);
            if (! $event->isOpen()) {
                throw Errors::conflict(self::ALREADY);
            }
            $this->cancel($event, $reason, 'staff', ActivityActor::staff($actor), $actor);
        });
    }

    /** Customer branch; the caller has locked and access-checked the event. */
    public function byCustomer(Event $event, string $reason, Customer $customer): void
    {
        $this->cancel($event, $reason, 'customer', ActivityActor::customer($customer), null);

        $recipients = PermissionHolders::activeInternalUserIds('events.assign');
        if ($event->assigned_executive_id !== null) {
            array_unshift($recipients, $event->assigned_executive_id);
        }
        Outbox::toUsers(
            Outbox::EVENT_CANCELLATION_REQUESTED,
            $recipients,
            "Customer cancelled {$event->label()}",
            $reason,
            "/app/events/{$event->id}",
            "customer-cancel:{$event->id}",
            null,
            ['eventId' => $event->id],
        );
    }

    /**
     * Bookings that block a cancellation (M3 spec § 3): for the event, those
     * not cancelled or completed (mock `cancelEvent`); for one service request,
     * any booking not cancelled (mock `cancelService`). Accepted lines without
     * a live booking are released by the cancellation instead.
     */
    public static function openBookings(string $eventId, ?string $serviceRequestId = null): int
    {
        $query = DB::table('bookings')->where('event_id', $eventId);
        if ($serviceRequestId !== null) {
            return $query->where('service_request_id', $serviceRequestId)->where('status', '!=', 'cancelled')->count();
        }

        return $query->whereNotIn('status', ['cancelled', 'completed'])->count();
    }

    public static function reason(mixed $reason): string
    {
        $reason = is_string($reason) ? trim($reason) : '';
        if ($reason === '') {
            throw Errors::invalid(['reason' => [self::REASON_REQUIRED]], self::REASON_REQUIRED);
        }
        if (mb_strlen($reason) > 1000) {
            throw Errors::invalid(['reason' => ['Use at most 1000 characters']]);
        }

        return $reason;
    }

    private function cancel(Event $event, string $reason, string $by, ActivityActor $actor, ?User $staff): void
    {
        if (self::openBookings($event->id) > 0) {
            throw Errors::conflict(self::OPEN_BOOKINGS);
        }

        $event->cancelled_at = Carbon::now();
        $event->cancellation_reason = $reason;
        $event->cancelled_by = $by;
        $event->save();

        $this->tasks->cancelForEvent($event->id);
        InvitationLifecycle::eventCancelled($event->id, $reason);
        ReleaseAcceptedLines::forEvent($event->id, self::RELEASED);
        $audit = Audit::record('event.cancelled', $event, reason: $reason, entityLabel: $event->label());
        EventActivity::record($event->id, 'event', $event->id, 'Event cancelled', $reason, $actor, internal: false);

        Outbox::toCustomer(
            Outbox::CUSTOMER_SUPPORT_UPDATE,
            $event->customer_id,
            $by === 'customer' ? 'Your event was cancelled' : 'Your event was cancelled by CatApp',
            $reason,
            "/events/{$event->id}",
            "event-cancelled:{$event->id}:{$audit->id}",
            ['eventId' => $event->id, 'cancelledBy' => $by],
        );

        $this->status->refresh($event);
    }
}
