<?php

declare(strict_types=1);

namespace App\Modules\Insights\Queries;

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Integration\PartnerRatings;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\EventStatus;
use App\Modules\Events\Domain\ServiceRequestStatus;
use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Queries\EventList;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\User;
use App\Modules\Insights\Support\InsightFilters;
use App\Modules\Partners\Domain\AccountStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `GET /admin/reports/{kind}` (console `ReportData`, mock `report`). Each
 * metric states its own definition. Figures that need support tickets or
 * payments are left out: the backend holds no such records.
 */
final class Reports
{
    public const KINDS = ['events', 'quotations', 'care', 'partners', 'finance'];

    /** @return array<string, mixed> */
    public function __invoke(User $viewer, string $kind, InsightFilters $f): array
    {
        if ($kind === 'finance' && ! $viewer->hasAnyPermission('reports.finance')) {
            throw new HttpException(403, 'You do not have access to financial reports.');
        }

        return [
            'kind' => $kind,
            'generatedAt' => Carbon::now()->toIso8601ZuluString(),
            'dataset' => 'live',
            ...match ($kind) {
                'events' => self::events($viewer, $f),
                'quotations' => self::quotations($viewer, $f),
                'care' => self::care($viewer, $f),
                'partners' => self::partners($viewer, $f),
                default => self::finance($viewer, $f),
            },
        ];
    }

    // ------------------------------------------------------------------ events

    /** @return array<string, mixed> */
    private static function events(User $viewer, InsightFilters $f): array
    {
        $events = self::enquiries($viewer, $f);
        $booked = self::bookedEventIds($viewer, $f);
        $converted = $events->filter(fn (stdClass $e): bool => isset($booked[$e->id]));

        $firstQuote = DB::table('quotation_versions')->join('quotations', 'quotations.id', '=', 'quotation_versions.quotation_id')
            ->whereIn('quotations.event_id', $f->period($f->events($viewer), 'events.created_at')->select('events.id'))
            ->groupBy('quotations.event_id')->selectRaw('quotations.event_id as id, min(quotation_versions.created_at) as at')->pluck('at', 'id');
        $hours = [];
        foreach ($events as $e) {
            if (isset($firstQuote[$e->id])) {
                $hours[] = self::hours((string) ($e->submitted_at ?? $e->created_at), (string) $firstQuote[$e->id]);
            }
        }

        $names = DB::table('event_categories')->selectRaw('id, '.EventList::localized('name').' as label')->pluck('label', 'id');
        $byType = [];
        foreach ($events->groupBy(fn (stdClass $e): string => (string) ($names[$e->category_id] ?? 'Other')) as $type => $group) {
            $n = $group->filter(fn (stdClass $e): bool => isset($booked[$e->id]))->count();
            $byType[] = ['type' => (string) $type, 'n' => $group->count(), 'booked' => $n, 'rate' => self::percent($n, $group->count())];
        }
        $bySource = [];
        foreach ($events->groupBy('lead_source') as $source => $group) {
            $bySource[] = ['source' => ucfirst(str_replace('_', ' ', (string) $source)), 'n' => $group->count()];
        }

        return [
            'metrics' => [
                self::metric('enquiries', 'Enquiries', $events->count(), 'count', 'Submitted (non-draft) events created in the period.'),
                self::metric('booked', 'Converted to booking', $converted->count(), 'count', 'Of those, events with at least one booked or completed service.'),
                self::metric('conversion', 'Conversion rate', self::percent($converted->count(), $events->count()), 'percent', 'Converted ÷ enquiries.'),
                self::metric('cancelled', 'Cancelled', $events->where('status', EventStatus::Cancelled->value)->count(), 'count', 'Of those, events cancelled at any stage.'),
                self::metric('time_to_quote', 'Avg. time to first quotation', self::mean($hours), 'hours', 'Hours from submission to the first partner quotation received.'),
            ],
            'tables' => [
                self::table('By event type', ['type' => ['Event type', 'text'], 'n' => ['Enquiries', 'count'], 'booked' => ['Booked', 'count'], 'rate' => ['Conversion', 'percent']], self::byDesc($byType, 'n')),
                self::table('By lead source', ['source' => ['Source', 'text'], 'n' => ['Enquiries', 'count']], self::byDesc($bySource, 'n')),
            ],
            'series' => [['label' => 'Enquiries', 'points' => self::monthly($events, fn (stdClass $e): int => 1)]],
        ];
    }

    // ------------------------------------------------------------------ quotations

    /** @return array<string, mixed> every figure follows the requests sent in the period */
    private static function quotations(User $viewer, InsightFilters $f): array
    {
        $requests = self::requests($viewer, $f);
        $quotes = DB::table('quotations')
            ->whereIn('quotation_request_id', $requests->pluck('id')->all())
            ->where('current_version', '>', 0)
            ->select(['id', 'quotation_request_id'])
            ->selectRaw("exists (select 1 from quotation_reviews r where r.quotation_id = quotations.id and r.action = 'approved') as was_approved")
            ->selectRaw("exists (select 1 from quotation_reviews r where r.quotation_id = quotations.id and r.action = 'revision_requested') as was_revised")
            ->get();
        $quoted = array_flip($quotes->pluck('quotation_request_id')->all());

        $names = CatalogNames::services(array_values($requests->pluck('service_category_id')->unique()->all()));
        $byService = [];
        foreach ($requests->groupBy('service_category_id') as $service => $group) {
            $got = $group->filter(fn (stdClass $r): bool => isset($quoted[$r->id]))->count();
            $byService[] = ['service' => $names[$service] ?? (string) $service, 'sent' => $group->count(), 'got' => $got, 'rate' => self::percent($got, $group->count())];
        }

        return [
            'metrics' => [
                self::metric('requests', 'Quotation requests sent', $requests->count(), 'count', 'Requests sent to partners in the period (without withdrawn ones).'),
                self::metric('received', 'Quotations received', $quotes->count(), 'count', 'Quotations submitted for those requests, alternatives included.'),
                self::metric('response_rate', 'Partner response rate', self::percent($requests->filter(self::responded(...))->count(), $requests->count()), 'percent', 'Requests the partner answered ÷ requests sent.'),
                self::metric('response_time', 'Avg. partner response time', self::mean(self::responseHours($requests)), 'hours', 'Hours from request sent to the partner first responding.'),
                self::metric('approval_rate', 'Approval rate', self::percent($quotes->filter(fn (stdClass $q): bool => (bool) $q->was_approved)->count(), $quotes->count()), 'percent', 'Quotations staff approved at least once ÷ received.'),
                self::metric('revisions', 'Revisions requested', $quotes->filter(fn (stdClass $q): bool => (bool) $q->was_revised)->count(), 'count', 'Quotations where staff asked the partner to revise.'),
            ],
            'tables' => [
                self::table('By service', ['service' => ['Service', 'text'], 'sent' => ['Requests', 'count'], 'got' => ['Quoted', 'count'], 'rate' => ['Quote rate', 'percent']], self::byDesc($byService, 'sent')),
            ],
        ];
    }

    // ------------------------------------------------------------------ customer care

    /** @return array<string, mixed> */
    private static function care(User $viewer, InsightFilters $f): array
    {
        $events = self::enquiries($viewer, $f);
        $booked = self::bookedEventIds($viewer, $f);
        $byExecutive = $events->whereNotNull('assigned_executive_id')->groupBy('assigned_executive_id');

        // Active executives, and anyone else who handled an event in the period.
        $staff = DB::table('users')->where('workspace', Workspace::Internal->value)
            ->when($f->executiveId !== null, fn ($q) => $q->where('id', $f->executiveId))
            ->where(fn ($w) => $w->whereIn('id', $byExecutive->keys()->all())
                ->orWhere(fn ($a) => $a->where('status', UserStatus::Active->value)
                    ->whereExists(fn ($r) => $r->selectRaw('1')->from('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                        ->whereColumn('user_roles.user_id', 'users.id')->where('roles.key', 'customer_care'))))
            ->orderBy('name')->orderBy('id')->get(['id', 'name']);
        $overdue = DB::table('tasks')->whereIn('assignee_id', $staff->pluck('id')->all())
            ->whereIn('status', TaskStatus::openValues())->where('due_at', '<', Carbon::now())
            ->groupBy('assignee_id')->selectRaw('assignee_id as id, count(*) as n')->pluck('n', 'id');

        $rows = [];
        foreach ($staff as $u) {
            /** @var Collection<int, stdClass> $mine */
            $mine = $byExecutive->get($u->id) ?? collect();
            $n = $mine->filter(fn (stdClass $e): bool => isset($booked[$e->id]))->count();
            $rows[] = ['name' => (string) $u->name, 'events' => $mine->count(), 'booked' => $n, 'rate' => self::percent($n, $mine->count()), 'overdue' => (int) ($overdue[$u->id] ?? 0)];
        }

        $ratings = $f->period($f->onEvents('reviews', $viewer), 'reviews.created_at')->whereNotNull('care_rating')->pluck('care_rating');
        $handled = $events->whereNotNull('assigned_executive_id');
        $won = $handled->filter(fn (stdClass $e): bool => isset($booked[$e->id]))->count();

        return [
            'metrics' => [
                self::metric('handled', 'Events handled', $handled->count(), 'count', 'Enquiries created in the period that have an executive.'),
                self::metric('unassigned', 'Still unassigned', $events->where('status', EventStatus::Unassigned->value)->count(), 'count', 'Enquiries created in the period that nobody has picked up.'),
                self::metric('conversion', 'Conversion rate', self::percent($won, $handled->count()), 'percent', 'Handled events with at least one booked or completed service ÷ events handled.'),
                self::metric('overdue', 'Overdue tasks', array_sum(array_column($rows, 'overdue')), 'count', 'Open tasks of the executives below that are past their due time right now.'),
                self::metric('csat', 'CatApp care rating', self::mean(array_values($ratings->map(fn (mixed $r): float => (float) $r)->all())), 'rating', 'Average 1–5 care rating in the reviews received in the period.'),
            ],
            'tables' => [
                self::table('Executive performance', ['name' => ['Executive', 'text'], 'events' => ['Events handled', 'count'], 'booked' => ['Converted', 'count'], 'rate' => ['Conversion', 'percent'], 'overdue' => ['Overdue tasks now', 'count']], self::byDesc($rows, 'events')),
            ],
        ];
    }

    // ------------------------------------------------------------------ partners

    /** @return array<string, mixed> */
    private static function partners(User $viewer, InsightFilters $f): array
    {
        $partners = DB::table('service_partners')->where('account_status', '!=', AccountStatus::Pending->value)
            ->when($f->serviceCategoryId !== null, fn ($q) => $q->whereExists(fn ($s) => $s->selectRaw('1')->from('partner_services')
                ->whereColumn('partner_services.partner_id', 'service_partners.id')
                ->where('partner_services.service_category_id', $f->serviceCategoryId)))
            ->orderBy('business_name')->orderBy('id')->get(['id', 'business_name', 'account_status']);
        $ids = array_values($partners->map(fn (stdClass $p): string => (string) $p->id)->all());

        $requests = self::requests($viewer, $f)->whereIn('partner_id', $ids);
        $byPartner = $requests->groupBy('partner_id');
        $bookings = $f->period($f->onEvents('bookings', $viewer, 'bookings.service_category_id'), 'bookings.created_at')
            ->groupBy('partner_id')
            ->selectRaw("partner_id as id, sum(case when status = 'cancelled' then 0 else 1 end) as active, sum(case when status = 'cancelled' then 1 else 0 end) as cancelled")
            ->get()->keyBy('id');
        $ratings = PartnerRatings::forMany($ids);

        $rows = [];
        foreach ($partners as $p) {
            /** @var Collection<int, stdClass> $mine */
            $mine = $byPartner->get($p->id) ?? collect();
            $b = $bookings->get($p->id);
            $rows[] = [
                'name' => (string) $p->business_name,
                'requests' => $mine->count(),
                'response' => self::percent($mine->filter(self::responded(...))->count(), $mine->count()),
                'hours' => self::mean(self::responseHours($mine)),
                'bookings' => (int) ($b->active ?? 0),
                'cancelled' => (int) ($b->cancelled ?? 0),
                'rating' => $ratings[(string) $p->id]['rating'],
            ];
        }
        $rated = array_values(array_filter(array_column($rows, 'rating'), fn (?float $r): bool => $r !== null));

        return [
            'metrics' => [
                self::metric('active', 'Active partners', $partners->where('account_status', AccountStatus::Active->value)->count(), 'count', 'Partners whose account is active now.'),
                self::metric('avg_rating', 'Average rating', self::mean($rated), 'rating', 'Average of the current ratings of the partners below (rated ones only).'),
                self::metric('response_rate', 'Response rate', self::percent($requests->filter(self::responded(...))->count(), $requests->count()), 'percent', 'Requests sent in the period that partners answered ÷ requests sent.'),
                self::metric('avg_response', 'Avg. response time', self::mean(self::responseHours($requests)), 'hours', 'Hours from request sent to the partner first responding, over all answered requests.'),
            ],
            'tables' => [
                self::table('Partner performance', [
                    'name' => ['Partner', 'text'], 'requests' => ['Requests', 'count'], 'response' => ['Response rate', 'percent'], 'hours' => ['Avg. response (h)', 'hours'],
                    'bookings' => ['Bookings', 'count'], 'cancelled' => ['Cancelled', 'count'], 'rating' => ['Rating now', 'rating'],
                ], self::byDesc($rows, 'bookings')),
            ],
        ];
    }

    // ------------------------------------------------------------------ finance

    /** @return array<string, mixed> booking values only; revenue and margin need `internal.finance.view` */
    private static function finance(User $viewer, InsightFilters $f): array
    {
        $internal = $viewer->hasAnyPermission('internal.finance.view');
        $all = $f->period($f->onEvents('bookings', $viewer, 'bookings.service_category_id'), 'bookings.created_at')
            ->get(['service_category_id', 'status', 'agreed_amount', 'margin', 'created_at']);
        [$cancelled, $active] = $all->partition(fn (stdClass $b): bool => $b->status === BookingStatus::Cancelled->value);
        $value = (int) $active->sum('agreed_amount');
        $margin = (int) $active->sum('margin');

        $metrics = [
            self::metric('bookings', 'Bookings', $active->count(), 'count', 'Bookings created in the period (without cancelled ones).'),
            self::metric('gbv', 'Gross booking value', $value, 'money', 'Customer price (tax inclusive) of those bookings.'),
            self::metric('average', 'Average booking value', $active->count() > 0 ? (int) round($value / $active->count()) : null, 'money', 'Gross booking value ÷ bookings.'),
        ];
        $columns = ['service' => ['Service', 'text'], 'n' => ['Bookings', 'count'], 'gbv' => ['Booking value', 'money']];
        if ($internal) {
            $metrics[] = self::metric('revenue', 'Platform revenue (expected)', $margin, 'money', 'Customer price minus partner payable on those bookings.');
            $metrics[] = self::metric('margin', 'Gross margin', self::percent($margin, $value), 'percent', 'Expected revenue ÷ gross booking value.');
            $columns['rev'] = ['Expected revenue', 'money'];
        }
        $metrics[] = self::metric('cancelled', 'Cancelled booking value', (int) $cancelled->sum('agreed_amount'), 'money', 'Customer price of bookings created in the period and cancelled since.');

        $names = CatalogNames::services(array_values($active->pluck('service_category_id')->unique()->all()));
        $rows = [];
        foreach ($active->groupBy('service_category_id') as $service => $group) {
            $row = ['service' => $names[$service] ?? (string) $service, 'n' => $group->count(), 'gbv' => (int) $group->sum('agreed_amount')];
            $rows[] = $internal ? [...$row, 'rev' => (int) $group->sum('margin')] : $row;
        }

        return [
            'metrics' => $metrics,
            'tables' => [self::table('Booking value by service', $columns, self::byDesc($rows, 'gbv'))],
            'series' => [['label' => 'Booking value', 'points' => self::monthly($active, fn (stdClass $b): int => (int) $b->agreed_amount)]],
        ];
    }

    // ------------------------------------------------------------------ shared data

    /** @return Collection<int, stdClass> non-draft events created in the period */
    private static function enquiries(User $viewer, InsightFilters $f): Collection
    {
        return $f->period($f->events($viewer), 'events.created_at')->get([
            'events.id', 'events.status_internal as status', 'events.category_id', 'events.lead_source',
            'events.assigned_executive_id', 'events.submitted_at', 'events.created_at',
        ]);
    }

    /** @return array<string, int> ids (as keys) of the period's events with a booked or completed service */
    private static function bookedEventIds(User $viewer, InsightFilters $f): array
    {
        /** @var list<string> $ids */
        $ids = DB::table('service_requests')
            ->whereIn('event_id', $f->period($f->events($viewer), 'events.created_at')->select('events.id'))
            ->whereIn('status_internal', [ServiceRequestStatus::Booked->value, ServiceRequestStatus::Completed->value])
            ->distinct()->pluck('event_id')->all();

        return array_flip($ids);
    }

    /** @return Collection<int, stdClass> quotation requests sent in the period, without withdrawn ones */
    private static function requests(User $viewer, InsightFilters $f): Collection
    {
        $query = $f->onEvents('quotation_requests', $viewer, 'service_requests.service_category_id')
            ->join('service_requests', 'service_requests.id', '=', 'quotation_requests.service_request_id')
            ->where('quotation_requests.status', '!=', 'withdrawn_by_admin');

        return $f->period($query, 'quotation_requests.sent_at')->get([
            'quotation_requests.id', 'quotation_requests.partner_id', 'quotation_requests.status',
            'quotation_requests.sent_at', 'quotation_requests.responded_at', 'service_requests.service_category_id',
        ]);
    }

    /** `PartnerStats` rule: answered at some point, quoted or declined. */
    private static function responded(stdClass $request): bool
    {
        return $request->responded_at !== null || in_array($request->status, ['quoted', 'declined'], true);
    }

    /**
     * @param  Collection<int, stdClass>  $requests
     * @return list<float>
     */
    private static function responseHours(Collection $requests): array
    {
        return array_values($requests->whereNotNull('responded_at')
            ->map(fn (stdClass $r): float => self::hours((string) $r->sent_at, (string) $r->responded_at))->all());
    }

    // ------------------------------------------------------------------ shapes and maths

    private static function hours(string $from, string $to): float
    {
        return max(0, Carbon::parse($to)->getTimestamp() - Carbon::parse($from)->getTimestamp()) / 3600;
    }

    /** @param list<float> $values */
    private static function mean(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / count($values), 1);
    }

    private static function percent(int $part, int $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }

    /**
     * Totals per IST month, with empty months between the first and the last filled in.
     *
     * @param  Collection<int, stdClass>  $rows  with `created_at`
     * @param  callable(stdClass): int  $value
     * @return list<array{x: string, y: int}>
     */
    private static function monthly(Collection $rows, callable $value): array
    {
        $totals = [];
        foreach ($rows as $row) {
            $month = substr(BusinessDate::of(Carbon::parse((string) $row->created_at)), 0, 7);
            $totals[$month] = ($totals[$month] ?? 0) + $value($row);
        }
        if ($totals === []) {
            return [];
        }
        $points = [];
        $last = max(array_keys($totals));
        for ($m = Carbon::parse(min(array_keys($totals)).'-01'); $m->format('Y-m') <= $last; $m = $m->copy()->addMonth()) {
            $points[] = ['x' => $m->format('Y-m'), 'y' => $totals[$m->format('Y-m')] ?? 0];
        }

        return $points;
    }

    /** @return array{key: string, label: string, value: int|float|null, format: string, definition: string} */
    private static function metric(string $key, string $label, int|float|null $value, string $format, string $definition): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value, 'format' => $format, 'definition' => $definition];
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $columns  key => [label, format]
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private static function table(string $title, array $columns, array $rows): array
    {
        $cols = [];
        foreach ($columns as $key => [$label, $format]) {
            $cols[] = ['key' => $key, 'label' => $label, 'format' => $format];
        }

        return ['title' => $title, 'columns' => $cols, 'rows' => $rows];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function byDesc(array $rows, string $key): array
    {
        usort($rows, fn (array $a, array $b): int => $b[$key] <=> $a[$key]);

        return $rows;
    }
}
