<?php

declare(strict_types=1);

namespace App\Modules\Insights\Support;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Queries\EventList;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Console `DashboardFilters`: `from` / `to` (IST dates, inclusive),
 * `serviceCategoryId`, `location`, `executiveId`.
 */
final class InsightFilters
{
    private function __construct(
        public readonly ?string $from,
        public readonly ?string $to,
        public readonly ?string $serviceCategoryId,
        public readonly ?string $location,
        public readonly ?string $executiveId,
    ) {}

    public static function from(Request $request): self
    {
        $get = function (string $name) use ($request): ?string {
            $v = $request->query($name);

            return is_string($v) && trim($v) !== '' ? trim($v) : null;
        };
        [$from, $to] = [$get('from'), $get('to')];
        foreach (['from' => $from, 'to' => $to] as $name => $value) {
            if ($value !== null && ! BusinessDate::isIsoDate($value)) {
                throw ValidationException::withMessages([$name => ['Use a date like 2026-12-31.']]);
            }
        }
        if ($from !== null && $to !== null && $from > $to) {
            throw ValidationException::withMessages(['to' => ['The end date must be on or after the start date.']]);
        }

        return new self($from, $to, $get('serviceCategoryId'), $get('location'), $get('executiveId'));
    }

    /** Restricts an instant column to the period (whole IST days). */
    public function period(Builder $query, string $column): Builder
    {
        if ($this->from !== null) {
            $query->where($column, '>=', Carbon::parse($this->from, BusinessDate::TIMEZONE)->startOfDay()->utc());
        }
        if ($this->to !== null) {
            $query->where($column, '<', Carbon::parse($this->to, BusinessDate::TIMEZONE)->addDay()->startOfDay()->utc());
        }

        return $query;
    }

    /**
     * Non-draft events the viewer can see that match the filters (not the
     * period). `$byService`: only events that include the chosen service;
     * pass false when the caller filters its own service column instead.
     */
    public function events(User $viewer, bool $byService = true): Builder
    {
        $query = DB::table('events')->where('events.is_draft', false);
        app(EventVisibility::class)->scope($query, $viewer);
        if ($this->executiveId !== null) {
            $query->where('events.assigned_executive_id', $this->executiveId);
        }
        if ($this->location !== null) {
            $query->whereRaw('lower(events.location) like ?', [EventList::like($this->location)]);
        }
        if ($byService && $this->serviceCategoryId !== null) {
            $query->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('service_requests')
                ->whereColumn('service_requests.event_id', 'events.id')
                ->where('service_requests.service_category_id', $this->serviceCategoryId));
        }

        return $query;
    }

    /** Rows of `$table` (with `event_id`) on visible events, limited to the chosen service when `$serviceColumn` is given. */
    public function onEvents(string $table, User $viewer, ?string $serviceColumn = null): Builder
    {
        $query = DB::table($table)->whereIn("{$table}.event_id", $this->events($viewer, $serviceColumn === null)->select('events.id'));
        if ($serviceColumn !== null && $this->serviceCategoryId !== null) {
            $query->where($serviceColumn, $this->serviceCategoryId);
        }

        return $query;
    }

    /** @return array<string, string> the non-period filters as `GET /admin/events` parameters */
    public function eventParams(): array
    {
        return array_filter([
            'serviceCategoryId' => $this->serviceCategoryId,
            'location' => $this->location,
            'executiveId' => $this->executiveId,
        ], fn (?string $v): bool => $v !== null);
    }
}
