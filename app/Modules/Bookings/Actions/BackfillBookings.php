<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions;

use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Proposals\Models\AcceptedLine;
use App\Modules\Proposals\Models\CustomerDecision;
use Illuminate\Support\Facades\DB;

/**
 * M2 → M3 backfill (spec § 3, migration `…100090`): every unreleased
 * accepted line without a booking becomes one through
 * `CreateBookingFromAcceptedLine` (dated the line's `created_at`, written
 * by the decision's actor), its open `confirm-booking:{lineId}` task is
 * re-keyed, and each touched event's statuses are recomputed. Lines are
 * handled oldest first, one transaction each. Idempotent.
 *
 * @return int the number of bookings created
 */
final class BackfillBookings
{
    public function __construct(private readonly EventStatusRefresher $status) {}

    public function run(): int
    {
        $created = 0;
        $events = [];
        $lines = AcceptedLine::query()->whereNull('released_at')->whereNull('booking_id')->orderBy('created_at')->orderBy('id')->get();
        foreach ($lines as $line) {
            DB::transaction(function () use ($line, &$created, &$events): void {
                /** @var AcceptedLine|null $locked */
                $locked = AcceptedLine::query()->whereKey($line->id)->lockForUpdate()->first();
                if ($locked === null || $locked->released_at !== null || $locked->booking_id !== null) {
                    return;
                }
                $decision = CustomerDecision::query()->findOrFail($locked->decision_id);
                $event = Event::query()->findOrFail($locked->event_id);
                // As the live flow: the customer, named as the decision stored it ("{customer} via {staff}" when recorded by staff).
                $actor = BookingActor::of('customer', $event->customer_id, $decision->actor_name);
                CreateBookingFromAcceptedLine::handle($locked, $actor, $locked->created_at);
                $created++;
                $events[$locked->event_id] = true;
            });
        }
        foreach (array_keys($events) as $eventId) {
            $event = Event::query()->find($eventId);
            if ($event !== null) {
                $this->status->refresh($event);
            }
        }

        return $created;
    }
}
