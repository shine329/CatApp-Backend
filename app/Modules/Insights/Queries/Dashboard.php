<?php

declare(strict_types=1);

namespace App\Modules\Insights\Queries;

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Customers\Http\Admin\UserRef;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\EventStatus;
use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Http\Admin\EventRowPresenter;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Task;
use App\Modules\Events\Queries\EventList;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\PermissionHolders;
use App\Modules\Identity\Support\UserAdminRules;
use App\Modules\Insights\Support\InsightFilters;
use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Http\Admin\PartnerRowResource;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerActivity;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Sourcing\Queries\OverdueInvitations;
use App\Modules\Sourcing\Support\PartnerStats;
use App\Shared\Http\Query\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `GET /admin/dashboard` (console `DashboardData`, mock `dashboard`). The
 * role decides the persona and the figures. An event figure is counted by
 * `EventList` with the same parameters its link carries, so the number always
 * equals the list it opens. Figures that need messages, support tickets or
 * payments are left out: the backend holds no such records.
 */
final class Dashboard
{
    private const ROWS = 8;

    private const EVENTS = ['events.view.all', 'events.view.assigned'];

    private const APPLICATIONS = ['applied', 'under_review', 'info_requested'];

    /** Console pipeline stages: key => [label, statuses]. */
    private const PIPELINE = [
        'new' => ['New & unassigned', ['submitted', 'unassigned']],
        'review' => ['Requirement review', ['underReview', 'clarificationRequired']],
        'quotes' => ['Collecting quotations', ['collectingQuotations']],
        'qreview' => ['Quotation review', ['quotationsUnderReview']],
        'proposal' => ['Awaiting customer', ['proposalPublished', 'awaitingCustomerDecision']],
        'confirm' => ['Confirming bookings', ['bookingConfirmationPending']],
        'booked' => ['Booked', ['partiallyBooked', 'fullyBooked', 'eventPreparation', 'inProgress']],
        'done' => ['Completed', ['completed']],
    ];

    public function __construct(
        private readonly EventList $events,
        private readonly OverdueInvitations $overdueInvitations,
    ) {}

    /** @return array<string, mixed> */
    public function __invoke(User $viewer, InsightFilters $f): array
    {
        $persona = self::persona($viewer);
        $overdue = ($this->overdueInvitations)(self::list(array_filter([
            'perPage' => (string) self::ROWS,
            'serviceCategoryId' => $f->serviceCategoryId,
        ])), $viewer);
        $finance = $viewer->hasAnyPermission('dashboard.finance') && $viewer->hasAnyPermission('internal.finance.view')
            ? self::finance($viewer, $f) : null;
        $seesPartners = $viewer->hasAnyPermission('partners.view');

        $out = [
            'persona' => $persona,
            'kpis' => $this->kpis($persona, $viewer, $f, $overdue['page']->total(), $finance),
            'pipeline' => self::pipeline($viewer, $f),
            ...$this->eventLists($persona, $viewer, $f),
            'overdueInvitations' => $overdue['rows'],
            'workload' => $viewer->hasAnyPermission('tasks.view.team') ? self::workload() : [],
            'activity' => self::activity($viewer, $f, $seesPartners),
            'partnerPerformance' => $seesPartners ? self::partnerPerformance($f) : [],
            'myTasks' => self::myTasks($viewer),
            'partnerApplications' => $seesPartners ? self::partnerApplications($f) : [],
        ];
        if ($finance !== null) {
            $out['finance'] = $finance;
        }

        return $out;
    }

    /** @return 'operations'|'accounts'|'partner_relations'|'care' */
    private static function persona(User $viewer): string
    {
        $roles = UserAdminRules::roleKeys($viewer);

        return match (true) {
            array_intersect(['super_admin', 'operations_manager'], $roles) !== [] => 'operations',
            in_array('accounts', $roles, true) => 'accounts',
            in_array('partner_relations', $roles, true) => 'partner_relations',
            default => 'care',
        };
    }

    // ------------------------------------------------------------------ key figures

    /**
     * @param  array{grossBookingValue: int, platformRevenue: int, grossMarginBp: int|null}|null  $finance
     * @return list<array<string, mixed>>
     */
    private function kpis(string $persona, User $viewer, InsightFilters $f, int $overdueInvitations, ?array $finance): array
    {
        $notDraft = array_values(array_diff(EventStatus::values(), ['draft']));
        $open = array_values(array_diff($notDraft, ['completed', 'cancelled']));
        $mine = ['scope' => 'mine'];
        $awaiting = ['status' => 'proposalPublished,awaitingCustomerDecision'];
        $today = BusinessDate::today();
        $inWeek = Carbon::parse($today)->addDays(7)->toDateString();

        $kpis = match ($persona) {
            'operations' => [
                $this->events('new', 'New enquiries', $viewer, $f, array_filter(['createdFrom' => $f->from, 'createdTo' => $f->to]) + ['status' => implode(',', $notDraft)], hint: 'Created in the selected period'),
                $this->events('unassigned', 'Unassigned', $viewer, $f, ['unassigned' => 'true'], 'warning'),
                $this->events('collecting', 'Collecting quotations', $viewer, $f, ['status' => 'collectingQuotations']),
                self::quotationsToReview($viewer, $f, false),
                $this->events('awaiting', 'Awaiting customer', $viewer, $f, $awaiting),
                self::bookings('confirm', 'Bookings to confirm', $viewer, $f, BookingStatus::pendingValues(), 'warning'),
                $this->events('upcoming', 'Events in next 7 days', $viewer, $f, ['dateFrom' => $today, 'dateTo' => $inWeek, 'status' => implode(',', array_diff($notDraft, ['cancelled']))]),
                $this->events('overdue_tasks', 'Overdue follow-ups', $viewer, $f, ['overdueFollowUps' => 'true'], 'danger', 'Events with a task past its due time'),
            ],
            'care' => [
                $this->events('mine', 'My open events', $viewer, $f, $mine + ['status' => implode(',', $open)]),
                $this->events('clarify', 'Needs clarification', $viewer, $f, $mine + ['status' => 'clarificationRequired'], 'warning'),
                self::quotationsToReview($viewer, $f, true),
                $this->events('awaiting', 'Awaiting customer', $viewer, $f, $mine + $awaiting),
                $this->events('overdue_tasks', 'Overdue follow-ups', $viewer, $f, $mine + ['overdueFollowUps' => 'true'], 'danger', 'My events with a task past its due time'),
            ],
            'accounts' => [
                self::bookings('confirmed', 'Confirmed bookings', $viewer, $f, [BookingStatus::Confirmed->value]),
            ],
            default => [
                self::partners('apps', 'Partner applications', $viewer, $f, ['verification' => implode(',', self::APPLICATIONS)], 'warning'),
                self::partners('active', 'Active partners', $viewer, $f, ['accountStatus' => AccountStatus::Active->value]),
                $viewer->hasAnyPermission('quotations.review', 'quotations.approve')
                    ? self::kpi('overdue_inv', 'Overdue quotation requests', $overdueInvitations, '/app/quotations', ['invitations' => 'overdue'], 'danger')
                    : self::kpi('overdue_inv', 'Overdue quotation requests', $overdueInvitations, null, [], 'danger'),
                self::partners('suspended', 'Suspended partners', $viewer, $f, ['accountStatus' => AccountStatus::Suspended->value]),
            ],
        };
        if ($finance !== null && $persona !== 'care') {
            $reports = $viewer->hasAnyPermission('reports.view') && $viewer->hasAnyPermission('reports.finance');
            $kpis[] = [
                ...self::kpi('gbv', 'Gross booking value', $finance['grossBookingValue'], $reports ? '/app/reports' : null,
                    array_filter(['kind' => 'finance', 'from' => $f->from, 'to' => $f->to, 'service' => $f->serviceCategoryId]),
                    hint: 'Customer price of bookings created in the period, without cancelled ones'),
                'format' => 'money',
            ];
        }

        return array_values(array_filter($kpis));
    }

    /**
     * @param  array<string, string>  $params
     * @return array<string, mixed>|null
     */
    private function events(string $key, string $label, User $viewer, InsightFilters $f, array $params, string $tone = 'neutral', ?string $hint = null): ?array
    {
        if (! $viewer->hasAnyPermission(...self::EVENTS)) {
            return null;
        }
        $params += $f->eventParams();
        $count = $this->events->query(self::list($params), $viewer)->reorder()->count();

        return self::kpi($key, $label, $count, '/app/events', $params, $tone, $hint);
    }

    /** @return array<string, mixed>|null */
    private static function quotationsToReview(User $viewer, InsightFilters $f, bool $mine): ?array
    {
        if (! $viewer->hasAnyPermission('quotations.review', 'quotations.approve')) {
            return null;
        }
        $query = $f->onEvents('quotations', $viewer, 'quotations.service_category_id')
            ->where('quotations.current_version', '>', 0)
            ->whereIn('quotations.status', QuotationStatus::openValues());
        if ($mine) {
            $query->whereIn('quotations.event_id', DB::table('events')->where('assigned_executive_id', $viewer->id)->select('id'));
        }

        return self::kpi('review', 'Quotations to review', $query->count(), '/app/quotations', array_filter([
            'status' => implode(',', QuotationStatus::openValues()),
            'service' => $f->serviceCategoryId,
            'mine' => $mine ? 'true' : null,
        ]));
    }

    /**
     * @param  list<string>  $statuses
     * @return array<string, mixed>|null
     */
    private static function bookings(string $key, string $label, User $viewer, InsightFilters $f, array $statuses, string $tone = 'neutral'): ?array
    {
        if (! $viewer->hasAnyPermission('bookings.view')) {
            return null;
        }
        $count = $f->onEvents('bookings', $viewer, 'bookings.service_category_id')->whereIn('bookings.status', $statuses)->count();

        return self::kpi($key, $label, $count, '/app/bookings', array_filter(['status' => implode(',', $statuses), 'service' => $f->serviceCategoryId]), $tone);
    }

    /**
     * @param  array{verification?: string, accountStatus?: string}  $params
     * @return array<string, mixed>|null
     */
    private static function partners(string $key, string $label, User $viewer, InsightFilters $f, array $params, string $tone = 'neutral'): ?array
    {
        if (! $viewer->hasAnyPermission('partners.view')) {
            return null;
        }
        $query = self::partnerQuery($f);
        if (isset($params['verification'])) {
            $query->whereIn('verification_status', explode(',', $params['verification']));
        }
        if (isset($params['accountStatus'])) {
            $query->where('account_status', $params['accountStatus']);
        }

        return self::kpi($key, $label, $query->count(), '/app/partners', array_filter([...$params, 'service' => $f->serviceCategoryId]), $tone);
    }

    /**
     * A warning or danger tone applies only while the figure is above zero.
     *
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private static function kpi(string $key, string $label, int $value, ?string $link, array $query = [], string $tone = 'neutral', ?string $hint = null): array
    {
        return array_filter([
            'key' => $key,
            'label' => $label,
            'value' => $value,
            'format' => 'count',
            'hint' => $hint,
            'link' => $link,
            'query' => $link !== null && $query !== [] ? $query : null,
            'tone' => $value > 0 ? $tone : 'neutral',
        ], fn (mixed $v): bool => $v !== null);
    }

    // ------------------------------------------------------------------ events

    /** @return list<array{key: string, label: string, count: int}> */
    private static function pipeline(User $viewer, InsightFilters $f): array
    {
        $counts = $f->events($viewer)->groupBy('events.status_internal')
            ->selectRaw('events.status_internal as status, count(*) as n')->pluck('n', 'status');
        $out = [];
        foreach (self::PIPELINE as $key => [$label, $statuses]) {
            $out[] = ['key' => $key, 'label' => $label, 'count' => (int) $counts->only($statuses)->sum()];
        }

        return $out;
    }

    /**
     * Needs attention (urgent first, then most overdue tasks; finished events
     * left out), events in the next 7 days, and the newest enquiries.
     *
     * @return array{attention: list<array<string, mixed>>, upcoming: list<array<string, mixed>>, recentEnquiries: list<array<string, mixed>>}
     */
    private function eventLists(string $persona, User $viewer, InsightFilters $f): array
    {
        $today = BusinessDate::today();
        $base = $f->eventParams();
        $query = fn (array $params): Builder => $this->events->query(self::list($params + $base), $viewer)
            ->where('events.is_draft', false)->reorder();

        $ids = [
            'attention' => $query(['attention' => 'true'] + ($persona === 'care' ? ['scope' => 'mine'] : []))
                ->whereNotIn('events.status_internal', ['completed', 'cancelled'])
                ->orderByRaw("case when events.priority = 'urgent' then 0 else 1 end")
                ->orderByDesc(EventList::overdueTaskQuery()->selectRaw('count(*)'))
                ->orderByDesc('events.last_activity_at')->orderBy('events.id')
                ->limit(self::ROWS)->pluck('events.id')->all(),
            'upcoming' => $query(['dateFrom' => $today, 'dateTo' => Carbon::parse($today)->addDays(7)->toDateString()])
                ->where('events.status_internal', '!=', EventStatus::Cancelled->value)
                ->orderBy('events.date')->orderBy('events.id')
                ->limit(self::ROWS)->pluck('events.id')->all(),
            'recentEnquiries' => $query([])->orderByDesc('events.created_at')->orderByDesc('events.id')
                ->limit(6)->pluck('events.id')->all(),
        ];

        $rows = [];
        foreach (EventRowPresenter::rows(Event::query()->with(EventRowPresenter::WITH)->whereIn('id', array_unique(array_merge(...array_values($ids))))->get()) as $row) {
            $rows[(string) $row['id']] = $row;
        }
        $pick = fn (array $list): array => array_values(array_map(fn (string $id): array => $rows[$id], $list));

        return [
            'attention' => $pick($ids['attention']),
            'upcoming' => $pick($ids['upcoming']),
            'recentEnquiries' => $pick($ids['recentEnquiries']),
        ];
    }

    // ------------------------------------------------------------------ team

    /** @return list<array<string, mixed>> open events and tasks per active event handler, busiest first */
    private static function workload(): array
    {
        $ids = PermissionHolders::activeInternalUserIds('events.view.assigned');
        $events = DB::table('events')->whereIn('assigned_executive_id', $ids)->where('is_draft', false)
            ->whereNotIn('status_internal', ['completed', 'cancelled'])
            ->groupBy('assigned_executive_id')->selectRaw('assigned_executive_id as id, count(*) as n')->pluck('n', 'id');
        $tasks = DB::table('tasks')->whereIn('assignee_id', $ids)->whereIn('status', TaskStatus::openValues())
            ->groupBy('assignee_id')
            ->selectRaw('assignee_id as id, count(*) as n, sum(case when due_at < ? then 1 else 0 end) as overdue', [Carbon::now()])
            ->get()->keyBy('id');

        $rows = [];
        foreach (User::query()->whereIn('id', $ids)->orderBy('name')->orderBy('id')->get() as $u) {
            $t = $tasks->get($u->id);
            $rows[] = [
                'user' => UserRef::of($u),
                'openEvents' => (int) ($events[$u->id] ?? 0),
                'openTasks' => (int) ($t->n ?? 0),
                'overdueTasks' => (int) ($t->overdue ?? 0),
            ];
        }
        usort($rows, fn (array $a, array $b): int => $b['openEvents'] <=> $a['openEvents']);

        return $rows;
    }

    /** @return list<array<string, mixed>> console `TaskView` */
    private static function myTasks(User $viewer): array
    {
        return array_values(Task::query()->where('assignee_id', $viewer->id)
            ->whereIn('status', TaskStatus::openValues())
            ->orderBy('due_at')->orderBy('id')->limit(self::ROWS)->get()
            ->map(fn (Task $t): array => [...$t->toConsole(), 'assigneeName' => $viewer->name, 'overdue' => $t->due_at->isPast()])
            ->all());
    }

    /** @return list<array<string, mixed>> newest entries; the detail text stays on the record's own page */
    private static function activity(User $viewer, InsightFilters $f, bool $seesPartners): array
    {
        return array_values(ActivityEntry::query()
            ->where(function (Builder $q) use ($viewer, $f, $seesPartners): void {
                $q->whereIn('event_id', $f->events($viewer)->select('events.id'));
                if ($seesPartners && $f->eventParams() === []) {
                    $q->orWhere(fn (Builder $p) => $p->whereNull('event_id')->where('subject_type', PartnerActivity::SUBJECT_TYPE));
                }
            })
            ->orderByDesc('created_at')->orderByDesc('id')->limit(12)->get()
            ->map(fn (ActivityEntry $a): array => array_diff_key($a->toConsole(), ['detail' => true]))
            ->all());
    }

    // ------------------------------------------------------------------ partners

    /** @return Builder<ServicePartner> */
    private static function partnerQuery(InsightFilters $f): Builder
    {
        return ServicePartner::query()->when($f->serviceCategoryId !== null, fn (Builder $q) => $q
            ->whereExists(fn ($s) => $s->selectRaw('1')->from('partner_services')
                ->whereColumn('partner_services.partner_id', 'service_partners.id')
                ->where('partner_services.service_category_id', $f->serviceCategoryId)));
    }

    /** @return list<array<string, mixed>> best rated active partners with their response figures */
    private static function partnerPerformance(InsightFilters $f): array
    {
        return self::partnerRows(self::partnerQuery($f)->where('account_status', AccountStatus::Active->value)
            ->orderByRaw('rating_avg is null')->orderByDesc('rating_avg')->orderByDesc('rating_count')
            ->orderBy('business_name')->orderBy('id')->limit(6));
    }

    /** @return list<array<string, mixed>> */
    private static function partnerApplications(InsightFilters $f): array
    {
        return self::partnerRows(self::partnerQuery($f)->whereIn('verification_status', self::APPLICATIONS)
            ->orderBy('created_at')->orderBy('id')->limit(self::ROWS));
    }

    /**
     * @param  Builder<ServicePartner>  $query
     * @return list<array<string, mixed>>
     */
    private static function partnerRows(Builder $query): array
    {
        $partners = $query->with('services')->get();
        $stats = PartnerStats::forMany(array_values($partners->map(fn (ServicePartner $p): string => $p->id)->all()));
        $rows = [];
        foreach ($partners as $p) {
            $row = new PartnerRowResource($p);
            $row->activeBookings = $stats[$p->id]['active'];
            $rows[] = [
                ...$row->toArray(request()),
                'responseRate' => $stats[$p->id]['responseRate'],
                'avgResponseHours' => $stats[$p->id]['avgResponseHours'],
            ];
        }

        return $rows;
    }

    // ------------------------------------------------------------------ finance

    /** @return array{grossBookingValue: int, platformRevenue: int, grossMarginBp: int|null} bookings created in the period, without cancelled ones */
    private static function finance(User $viewer, InsightFilters $f): array
    {
        $query = $f->onEvents('bookings', $viewer, 'bookings.service_category_id')
            ->where('bookings.status', '!=', BookingStatus::Cancelled->value);
        $row = $f->period($query, 'bookings.created_at')
            ->selectRaw('coalesce(sum(agreed_amount), 0) as value, coalesce(sum(margin), 0) as margin')->first();
        $value = (int) ($row->value ?? 0);
        $margin = (int) ($row->margin ?? 0);

        return [
            'grossBookingValue' => $value,
            'platformRevenue' => $margin,
            'grossMarginBp' => $value > 0 ? (int) round($margin * 10000 / $value) : null,
        ];
    }

    /** @param array<string, string> $params */
    private static function list(array $params): ListQuery
    {
        return ListQuery::from(new Request($params));
    }
}
