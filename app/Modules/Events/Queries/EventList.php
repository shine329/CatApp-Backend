<?php

declare(strict_types=1);

namespace App\Modules\Events\Queries;

use App\Modules\Customers\Domain\LeadSource;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\EventStatus;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Domain\ServiceRequestStatus;
use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Http\Admin\EventRowPresenter;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * `GET /admin/events` and its CSV export (console `EventQuery`, spec § 6.5,
 * mock `listEvents`). Every filter runs in SQL on the stored derived
 * statuses; rows the caller cannot see (`canSeeEvent`) never match.
 */
final class EventList
{
    /** Public sort key => SQL expression (null: handled specially). */
    private const SORTS = [
        'reference' => 'events.reference',
        'name' => 'events.name',
        'categoryId' => 'events.category_id',
        'categoryName' => null,
        'customerName' => null,
        'date' => 'events.date',
        'location' => 'events.location',
        'guestCount' => 'events.guest_count',
        'budgetLabel' => null,
        'executive' => null,
        'status' => 'events.status_internal',
        'priority' => null,
        'lastActivityAt' => 'events.last_activity_at',
        'createdAt' => 'events.created_at',
        'leadSource' => 'events.lead_source',
        'overdueTasks' => null,
    ];

    public function __construct(private readonly EventVisibility $visibility) {}

    /** @return LengthAwarePaginator<int, Event> */
    public function paginate(ListQuery $list, User $viewer): LengthAwarePaginator
    {
        /** @var LengthAwarePaginator<int, Event> $page */
        $page = $list->paginate($this->query($list, $viewer)->with(EventRowPresenter::WITH));

        return $page;
    }

    /** @return Builder<Event> */
    public function query(ListQuery $list, User $viewer): Builder
    {
        $query = Event::query()->select('events.*');
        $this->visibility->scope($query, $viewer);

        $scope = $list->string('scope');
        if ($scope === 'mine') {
            $query->where('events.assigned_executive_id', $viewer->id);
        } elseif ($scope === 'requests') {
            $query->whereIn('events.status_internal', [...EventStatus::PIPELINE, EventStatus::Draft->value]);
        } elseif ($scope !== null && $scope !== 'all') {
            throw ValidationException::withMessages(['scope' => ['Use requests, all or mine.']]);
        }

        $statuses = $list->list('status');
        if ($statuses !== []) {
            self::assertIn('status', $statuses, EventStatus::values());
            $query->whereIn('events.status_internal', $statuses);
        }
        foreach (['categoryId' => 'category_id', 'executiveId' => 'assigned_executive_id', 'customerId' => 'customer_id'] as $param => $column) {
            if (($v = $list->string($param)) !== null) {
                $query->where("events.{$column}", $v);
            }
        }
        if (($v = $list->string('leadSource')) !== null) {
            self::assertIn('leadSource', [$v], LeadSource::values());
            $query->where('events.lead_source', $v);
        }
        $priorities = $list->list('priority');
        if ($priorities !== []) {
            self::assertIn('priority', $priorities, array_map(fn (Priority $p): string => $p->value, Priority::cases()));
            $query->whereIn('events.priority', $priorities);
        }
        if (($sid = $list->string('serviceCategoryId')) !== null) {
            $query->whereExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('service_requests')
                ->whereColumn('service_requests.event_id', 'events.id')
                ->where('service_requests.service_category_id', $sid));
        }
        if (($loc = $list->string('location')) !== null) {
            $query->whereRaw('lower(events.location) like ?', [self::like($loc)]);
        }
        if (($from = self::date($list, 'dateFrom')) !== null) {
            $query->whereNotNull('events.date')->where('events.date', '>=', $from);
        }
        if (($to = self::date($list, 'dateTo')) !== null) {
            $query->whereNotNull('events.date')->where('events.date', '<=', $to);
        }
        if (($from = self::date($list, 'createdFrom')) !== null) {
            $query->where('events.created_at', '>=', Carbon::parse($from, BusinessDate::TIMEZONE)->startOfDay()->utc());
        }
        if (($to = self::date($list, 'createdTo')) !== null) {
            $query->where('events.created_at', '<', Carbon::parse($to, BusinessDate::TIMEZONE)->addDay()->startOfDay()->utc());
        }
        if ($list->bool('unassigned') === true) {
            $query->whereNull('events.assigned_executive_id')->where('events.is_draft', false)->whereNull('events.cancelled_at');
        }
        if ($list->bool('overdueFollowUps') === true) {
            $query->whereExists(self::overdueTaskQuery());
        }
        if ($list->bool('attention') === true) {
            $query->where(function (Builder $q): void {
                $q->whereExists(self::overdueTaskQuery())
                    ->orWhere('events.priority', Priority::Urgent->value)
                    ->orWhereIn('events.status_internal', [EventStatus::ClarificationRequired->value, EventStatus::Unassigned->value]);
            });
        }
        $this->quotationState($query, $list->string('quotationState'));
        $this->bookingState($query, $list->string('bookingState'));

        if ($list->search !== null) {
            $like = self::like($list->search);
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('lower(events.reference) like ?', [$like])
                    ->orWhereRaw('lower(events.name) like ?', [$like])
                    ->orWhereRaw('lower(events.location) like ?', [$like])
                    ->orWhereExists(fn (QueryBuilder $s) => $s->selectRaw('1')->from('customers')
                        ->whereColumn('customers.id', 'events.customer_id')
                        ->whereRaw('lower(customers.name) like ?', [$like]))
                    ->orWhereExists(fn (QueryBuilder $s) => $s->selectRaw('1')->from('event_categories')
                        ->whereColumn('event_categories.id', 'events.category_id')
                        ->whereRaw('lower('.self::localized('event_categories.name').') like ?', [$like]));
            });
        }

        $this->sort($query, $list);

        return $query;
    }

    /** @param Builder<Event> $query */
    private function quotationState(Builder $query, ?string $state): void
    {
        if ($state === null) {
            return;
        }
        // Mock `quotationState` on `quotationProgress`: none = no invitation (other than
        // withdrawn by CatApp); approved = at least one approved quotation.
        match ($state) {
            'none' => $query->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('quotation_requests')
                ->whereColumn('quotation_requests.event_id', 'events.id')
                ->where('quotation_requests.status', '!=', 'withdrawn_by_admin')),
            'collecting' => $query->whereExists(self::srWithStatus([ServiceRequestStatus::CollectingQuotations])),
            'in_review' => $query->whereExists(self::srWithStatus([ServiceRequestStatus::QuotationsUnderReview])),
            'approved' => $query->whereExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('quotations')
                ->whereColumn('quotations.event_id', 'events.id')
                ->where('quotations.status', 'approved')),
            default => throw ValidationException::withMessages(['quotationState' => ['Use none, collecting, in_review or approved.']]),
        };
    }

    /** @param Builder<Event> $query */
    private function bookingState(Builder $query, ?string $state): void
    {
        if ($state === null) {
            return;
        }
        $booked = '(select count(*) from service_requests b where b.event_id = events.id and b.status_internal in (\'booked\', \'completed\'))';
        $active = '(select count(*) from service_requests a where a.event_id = events.id and a.cancelled_at is null)';
        match ($state) {
            'none' => $query->whereRaw("{$booked} = 0"),
            'partial' => $query->whereRaw("{$booked} > 0 and {$booked} < {$active}"),
            'full' => $query->whereRaw("{$active} > 0 and {$booked} = {$active}"),
            default => throw ValidationException::withMessages(['bookingState' => ['Use none, partial or full.']]),
        };
    }

    /** @param Builder<Event> $query */
    private function sort(Builder $query, ListQuery $list): void
    {
        $key = $list->sort ?? 'lastActivityAt';
        // Mock `sortBy(rows, q.sort, q.dir ?? 'desc', …)`: descending unless asked otherwise.
        $dir = $list->string('dir') !== null ? $list->dir : 'desc';
        if (! array_key_exists($key, self::SORTS)) {
            throw ValidationException::withMessages(['sort' => ['Sort by one of: '.implode(', ', array_keys(self::SORTS)).'.']]);
        }

        match ($key) {
            'categoryName' => $query->orderBy(DB::table('event_categories')->selectRaw(self::localized('event_categories.name'))->whereColumn('event_categories.id', 'events.category_id')->limit(1), $dir),
            'customerName' => $query->orderBy(DB::table('customers')->select('name')->whereColumn('customers.id', 'events.customer_id')->limit(1), $dir),
            'executive' => $query->orderBy(DB::table('users')->select('name')->whereColumn('users.id', 'events.assigned_executive_id')->limit(1), $dir),
            'budgetLabel' => $query->orderByRaw("coalesce(events.budget_amount, events.budget_max, events.budget_min, 0) {$dir}"),
            'priority' => $query->orderByRaw("case events.priority when 'low' then 0 when 'normal' then 1 when 'high' then 2 else 3 end {$dir}"),
            'overdueTasks' => $query->orderBy(self::overdueTaskQuery()->selectRaw('count(*)'), $dir),
            default => $query->orderBy((string) self::SORTS[$key], $dir),
        };
        $query->orderBy('events.id', $dir);
    }

    public static function overdueTaskQuery(): QueryBuilder
    {
        return DB::table('tasks')
            ->whereColumn('tasks.event_id', 'events.id')
            ->whereIn('tasks.status', TaskStatus::openValues())
            ->where('tasks.due_at', '<', Carbon::now());
    }

    /** @param list<ServiceRequestStatus> $statuses */
    private static function srWithStatus(array $statuses): \Closure
    {
        return fn (QueryBuilder $q) => $q->selectRaw('1')->from('service_requests')
            ->whereColumn('service_requests.event_id', 'events.id')
            ->whereIn('service_requests.status_internal', array_map(fn (ServiceRequestStatus $s): string => $s->value, $statuses));
    }

    /** SQL for the English text of a `{"en": …}` jsonb column. */
    public static function localized(string $column): string
    {
        return DB::getDriverName() === 'pgsql' ? "({$column}->>'en')" : "json_extract({$column}, '$.en')";
    }

    public static function like(string $search): string
    {
        return '%'.addcslashes(mb_strtolower(trim($search)), '%_\\').'%';
    }

    private static function date(ListQuery $list, string $name): ?string
    {
        $v = $list->string($name);
        if ($v !== null && ! BusinessDate::isIsoDate($v)) {
            throw ValidationException::withMessages([$name => ['Use the format yyyy-MM-dd.']]);
        }

        return $v;
    }

    /**
     * @param  list<string>  $values
     * @param  list<string>  $allowed
     */
    private static function assertIn(string $name, array $values, array $allowed): void
    {
        foreach ($values as $v) {
            if (! in_array($v, $allowed, true)) {
                throw ValidationException::withMessages([$name => ["Unknown value: {$v}."]]);
            }
        }
    }
}
