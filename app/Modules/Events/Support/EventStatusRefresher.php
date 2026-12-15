<?php

declare(strict_types=1);

namespace App\Modules\Events\Support;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\StatusDerivation;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use Illuminate\Support\Facades\DB;

/**
 * Recomputes and stores the derived statuses of an event and its service
 * requests (spec § 6.2, § 6.3). Called at the end of every Action that
 * touches an event or one of its service requests, and by the daily
 * `events:refresh-statuses` command. Writes go through the query builder so
 * derived columns never bump `version`.
 */
final class EventStatusRefresher
{
    public function refresh(Event $event, ?string $today = null): void
    {
        $today ??= BusinessDate::today();
        $fresh = Event::query()->find($event->id);
        if ($fresh === null) {
            return;
        }
        $srs = ServiceRequest::query()->where('event_id', $event->id)->orderBy('sort_order')->orderBy('created_at')->get();
        $graph = EventGraphs::of($fresh, $srs);

        foreach ($srs as $sr) {
            $status = StatusDerivation::serviceRequest($graph, ['id' => $sr->id, 'cancelled' => $sr->cancelled_at !== null, 'clarificationOpen' => $sr->clarification_open]);
            if ($sr->status_internal !== $status || $sr->status_customer !== $status->customerCode()) {
                DB::table('service_requests')->where('id', $sr->id)->update([
                    'status_internal' => $status->value,
                    'status_customer' => $status->customerCode(),
                ]);
            }
        }

        $status = StatusDerivation::event($graph, $today);
        if ($fresh->status_internal !== $status || $fresh->status_customer !== $status->customerCode()) {
            DB::table('events')->where('id', $event->id)->update([
                'status_internal' => $status->value,
                'status_customer' => $status->customerCode(),
            ]);
        }

        // Keep the caller's instance in step without marking it dirty.
        $event->setRawAttributes(array_merge($event->getAttributes(), [
            'status_internal' => $status->value,
            'status_customer' => $status->customerCode(),
        ]), true);
        $event->unsetRelation('serviceRequests');
    }
}
