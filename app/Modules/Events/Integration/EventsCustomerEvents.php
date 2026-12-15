<?php

declare(strict_types=1);

namespace App\Modules\Events\Integration;

use App\Modules\Customers\Domain\CustomerEvents;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Http\Admin\EventRowPresenter;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Customers port (spec § 4.3): row figures, the customer's event rows and
 * activity, customer-subject activity, and merge moves. Bookings, payments,
 * tickets and conversations arrive in M3–M4 (zero until then).
 */
final class EventsCustomerEvents implements CustomerEvents
{
    public function __construct(private readonly EventVisibility $visibility) {}

    public function summaries(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }
        $rows = self::figures()->whereIn('customer_id', $customerIds)->get();

        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->customer_id] = [
                'eventCount' => (int) $r->event_count,
                'activeEvents' => (int) $r->active_events,
                'bookedValue' => 0,
            ];
        }

        return $out;
    }

    public function orderByMetric(Builder $query, string $metric, string $direction): void
    {
        if ($metric === 'bookedValue') {
            return; // Zero for everyone until bookings exist (M3); the caller's tie-breaker orders them.
        }
        $column = $metric === 'activeEvents' ? 'active_events' : 'event_count';
        $dir = $direction === 'desc' ? 'desc' : 'asc';

        $query->orderBy(
            DB::query()->fromSub(self::figures(), 'f')->whereColumn('f.customer_id', 'customers.id')->select("f.{$column}"),
            $dir,
        );
    }

    public function eventRows(Customer $customer, User $viewer): array
    {
        $events = $this->visibility->scope(Event::query(), $viewer)
            ->with(EventRowPresenter::WITH)
            ->where('customer_id', $customer->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        return EventRowPresenter::rows($events);
    }

    public function activity(Customer $customer, User $viewer, int $limit): array
    {
        $eventIds = $this->visibility->scope(DB::table('events')->select('events.id'), $viewer)->where('events.customer_id', $customer->id);

        $entries = ActivityEntry::query()
            ->where(fn ($q) => $q
                ->whereIn('event_id', $eventIds)
                ->orWhere(fn ($q) => $q->where('subject_type', 'customer')->where('subject_id', $customer->id)))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, min($limit, 500)))
            ->get();

        return array_values($entries->map(fn (ActivityEntry $a): array => $a->toConsole())->all());
    }

    public function recordCustomerActivity(Customer $customer, string $title, ?string $detail, User $actor): void
    {
        EventActivity::record(null, 'customer', $customer->id, $title, $detail, ActivityActor::staff($actor));
    }

    public function moveToCustomer(Customer $source, Customer $target): array
    {
        $moved = Event::query()->where('customer_id', $source->id)->toBase()->update([
            'customer_id' => $target->id,
            'version' => DB::raw('version + 1'),
            'updated_at' => now(),
        ]);

        return ['events' => $moved, 'bookings' => 0, 'payments' => 0, 'tickets' => 0, 'conversations' => 0];
    }

    /**
     * Per customer: `event_count` (all but customer-created drafts) and
     * `active_events` (not draft, not cancelled, not closed).
     */
    private static function figures(): QueryBuilder
    {
        return DB::table('events')
            ->select('customer_id')
            ->selectRaw('count(*) filter (where not is_draft or created_by_staff_id is not null) as event_count')
            ->selectRaw('count(*) filter (where not is_draft and cancelled_at is null and closed_at is null) as active_events')
            ->groupBy('customer_id');
    }
}
