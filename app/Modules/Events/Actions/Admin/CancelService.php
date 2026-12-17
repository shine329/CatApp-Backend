<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Actions\ReleaseAcceptedLines;
use App\Modules\Sourcing\Integration\InvitationLifecycle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/service-requests/{id}/cancel` (mock `cancelService`): a live
 * booking → 409; reason required (422) and already cancelled → 409
 * (additions). Sets the cancellation; open tasks related to the request are
 * cancelled; open invitations are withdrawn and their partners told, and the
 * request's unreleased accepted line is released ("Service cancelled", M2
 * spec § 7.6, decision 13); audit
 * `service_request.cancelled`; customer-visible activity; recompute.
 */
final class CancelService
{
    public const RELEASED = 'Service cancelled';

    public const HAS_BOOKING = 'This service has a booking. Cancel the booking instead.';

    public function __construct(
        private readonly EventVisibility $visibility,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, mixed $reason, User $actor): void
    {
        $sr = $this->visibility->findServiceRequestOrFail($id, $actor);
        $reason = CancelEvent::reason($reason);

        DB::transaction(function () use ($sr, $reason, $actor): void {
            /** @var Event $event */
            $event = Event::query()->whereKey($sr->event_id)->lockForUpdate()->firstOrFail();
            /** @var ServiceRequest $locked */
            $locked = ServiceRequest::query()->whereKey($sr->id)->lockForUpdate()->firstOrFail();
            if ($locked->isCancelled()) {
                throw Errors::conflict(UpdateRequirements::CANCELLED);
            }
            if (CancelEvent::openBookings($event->id, $locked->id) > 0) {
                throw Errors::conflict(self::HAS_BOOKING);
            }

            $locked->cancelled_at = Carbon::now();
            $locked->cancellation_reason = $reason;
            $locked->save();
            $event->touch();

            $this->tasks->cancelForRelated('service_request', $locked->id);
            InvitationLifecycle::serviceRequestCancelled($locked, $reason, $actor);
            ReleaseAcceptedLines::forServiceRequest($locked->id, self::RELEASED);
            Audit::record('service_request.cancelled', $locked, reason: $reason, entityLabel: $locked->reference);
            EventActivity::record(
                $event->id,
                'service_request',
                $locked->id,
                'Service cancelled: '.CatalogNames::service($locked->service_category_id),
                $reason,
                ActivityActor::staff($actor),
                internal: false,
            );

            $this->status->refresh($event);
        });
    }
}
