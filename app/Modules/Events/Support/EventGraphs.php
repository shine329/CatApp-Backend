<?php

declare(strict_types=1);

namespace App\Modules\Events\Support;

use App\Modules\Events\Domain\EventGraph;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;

/**
 * Builds the `EventGraph` of an event from its rows. In M1 there are no
 * invitations, quotations, proposals or bookings, so those lists are empty;
 * M2/M3 load them here.
 */
final class EventGraphs
{
    /** @param iterable<ServiceRequest>|null $serviceRequests defaults to the loaded `serviceRequests` relation */
    public static function of(Event $event, ?iterable $serviceRequests = null): EventGraph
    {
        $srs = [];
        foreach ($serviceRequests ?? $event->serviceRequests as $sr) {
            $srs[] = [
                'id' => $sr->id,
                'cancelled' => $sr->cancelled_at !== null,
                'clarificationOpen' => $sr->clarification_open,
            ];
        }

        return new EventGraph(
            event: [
                'isDraft' => $event->is_draft,
                'cancelled' => $event->cancelled_at !== null,
                'closed' => $event->closed_at !== null,
                'assignedExecutiveId' => $event->assigned_executive_id,
                'clarificationOpen' => $event->clarification_open,
                'verified' => $event->requirements_verified_at !== null,
                'date' => $event->dateString(),
            ],
            serviceRequests: $srs,
        );
    }
}
