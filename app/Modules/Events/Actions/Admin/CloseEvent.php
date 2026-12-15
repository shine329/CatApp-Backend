<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventGraphs;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/events/{id}/close` (mock `closeEvent`): unfinished bookings →
 * 409 "{n} booking(s) are not completed yet."; drafts and closed/cancelled
 * events → 409 (addition). Sets `closed_at`; audit `event.closed`;
 * customer-visible activity "Event closed"; recompute → `completed`.
 */
final class CloseEvent
{
    public const NOT_OPEN = 'Only submitted, open events can be closed.';

    public function __construct(
        private readonly EventVisibility $visibility,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, User $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $event = $this->visibility->findOrFail($id, $actor, lock: true);
            if ($event->is_draft || ! $event->isOpen()) {
                throw Errors::conflict(self::NOT_OPEN);
            }
            $graph = EventGraphs::of($event, $event->serviceRequests()->get());
            $open = count(array_filter($graph->bookings, fn (array $b): bool => ! in_array($b['status'], ['completed', 'cancelled'], true)));
            if ($open > 0) {
                throw Errors::conflict("{$open} booking(s) are not completed yet.");
            }

            $event->closed_at = Carbon::now();
            $event->save();

            Audit::record('event.closed', $event, entityLabel: $event->label());
            EventActivity::record($event->id, 'event', $event->id, 'Event closed', null, ActivityActor::staff($actor), internal: false);
            $this->status->refresh($event);
        });
    }
}
