<?php

declare(strict_types=1);

namespace App\Modules\Events\Http\Admin;

use App\Modules\Customers\Http\Admin\UserRef;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\MoneyFormat;
use App\Modules\Events\Domain\NextAction;
use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\EventGraphs;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Console `EventRow` (spec § 6.5, mock `eventRow`) for a page of events in a
 * fixed number of queries. `status` is the stored derived status; the next
 * action is derived from the event graph; the M2 facts of the whole page
 * are loaded once (`EventGraphs::sourcingFacts`).
 *
 * @phpstan-import-type SourcingFacts from EventGraphs
 */
final class EventRowPresenter
{
    /** Relations every caller must eager-load. */
    public const WITH = ['customer', 'category', 'executive', 'serviceRequests'];

    /**
     * @param  iterable<Event>  $events  with self::WITH loaded
     * @return list<array<string, mixed>>
     */
    public static function rows(iterable $events): array
    {
        $list = [];
        foreach ($events as $e) {
            $list[] = $e;
        }
        if ($list === []) {
            return [];
        }

        $serviceIds = [];
        foreach ($list as $e) {
            foreach ($e->serviceRequests as $sr) {
                $serviceIds[] = $sr->service_category_id;
            }
        }
        $serviceNames = CatalogNames::services($serviceIds);
        $overdue = self::overdueTasks(array_map(fn (Event $e): string => $e->id, $list));
        $today = BusinessDate::today();
        $facts = EventGraphs::sourcingFacts(array_map(fn (Event $e): string => $e->id, $list));

        return array_map(function (Event $e) use ($serviceNames, $overdue, $today, $facts): array {
            $graph = EventGraphs::of($e, null, $facts[$e->id]);
            $next = NextAction::for($graph, $e->status_internal, $today);

            return array_filter([
                'id' => $e->id,
                'reference' => $e->reference ?? '',
                'name' => $e->name,
                'categoryId' => $e->category_id ?? '',
                'categoryName' => $e->category !== null ? $e->category->name : ($e->category_id ?? ''),
                'customerId' => $e->customer_id,
                'customerName' => $e->customer->name,
                'date' => $e->dateString(),
                'location' => $e->location,
                'guestCount' => $e->guest_count,
                'services' => array_values($e->serviceRequests->map(fn (ServiceRequest $s): array => [
                    'id' => $s->id,
                    'serviceCategoryId' => $s->service_category_id,
                    'name' => $serviceNames[$s->service_category_id] ?? $s->service_category_id,
                    'status' => $s->status_internal->value,
                ])->all()),
                'budgetLabel' => MoneyFormat::budgetLabel($e->budget_mode, $e->budget_amount, $e->budget_min, $e->budget_max),
                'executive' => UserRef::of($e->executive),
                'quotationProgress' => self::quotationProgress($facts[$e->id]),
                'status' => $e->status_internal->value,
                'nextAction' => $next['label'] ?? null,
                'priority' => $e->priority->value,
                'lastActivityAt' => $e->last_activity_at->toIso8601ZuluString(),
                'createdAt' => $e->created_at?->toIso8601ZuluString(),
                'leadSource' => $e->lead_source->value,
                'overdueTasks' => $overdue[$e->id] ?? 0,
                'version' => $e->version,
            ], fn ($v) => $v !== null);
        }, $list);
    }

    /**
     * Mock `quotationProgress`: invitations not withdrawn by CatApp, quotations
     * with a submitted version, approved quotations.
     *
     * @param  SourcingFacts  $facts
     * @return array{requested: int, received: int, approved: int}
     */
    public static function quotationProgress(array $facts): array
    {
        return [
            'requested' => count(array_filter($facts['invitations'], fn (array $i): bool => $i['status'] !== 'withdrawn_by_admin')),
            'received' => count(array_filter($facts['quotations'], fn (array $q): bool => $q['hasVersions'])),
            'approved' => count(array_filter($facts['quotations'], fn (array $q): bool => $q['status'] === 'approved')),
        ];
    }

    /**
     * Open or in-progress tasks past their due time, per event.
     *
     * @param  list<string>  $eventIds
     * @return array<string, int>
     */
    public static function overdueTasks(array $eventIds): array
    {
        /** @var array<string, int> $counts */
        $counts = DB::table('tasks')
            ->whereIn('event_id', $eventIds)
            ->whereIn('status', TaskStatus::openValues())
            ->where('due_at', '<', Carbon::now())
            ->groupBy('event_id')
            ->selectRaw('event_id, count(*) as n')
            ->pluck('n', 'event_id')
            ->map(fn ($n): int => (int) $n)
            ->all();

        return $counts;
    }
}
