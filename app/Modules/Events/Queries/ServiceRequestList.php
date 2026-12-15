<?php

declare(strict_types=1);

namespace App\Modules\Events\Queries;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\ServiceRequestStatus;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * `GET /admin/service-requests` (console `ServiceRequestQuery`, mock
 * `listServiceRequests`, spec § 6.5): service requests of non-draft events
 * the caller can see. Default order: event date ascending, undated last.
 */
final class ServiceRequestList
{
    private const SORTS = [
        'reference' => 'service_requests.reference',
        'status' => 'service_requests.status_internal',
        'createdAt' => 'service_requests.created_at',
        'eventReference' => 'events.reference',
        'eventName' => 'events.name',
        'eventDate' => 'events.date',
        'categoryName' => null,
        'executive' => null,
        'overdueInvitations' => null,
    ];

    public function __construct(private readonly EventVisibility $visibility) {}

    /** @return LengthAwarePaginator<int, ServiceRequest> */
    public function paginate(ListQuery $list, User $viewer): LengthAwarePaginator
    {
        $query = ServiceRequest::query()
            ->select('service_requests.*')
            ->join('events', 'events.id', '=', 'service_requests.event_id')
            ->where('events.is_draft', false)
            ->with(['event.executive']);
        $this->visibility->scope($query, $viewer);

        $statuses = $list->list('status');
        foreach ($statuses as $s) {
            if (ServiceRequestStatus::tryFrom($s) === null) {
                throw ValidationException::withMessages(['status' => ["Unknown value: {$s}."]]);
            }
        }
        if ($statuses !== []) {
            $query->whereIn('service_requests.status_internal', $statuses);
        }
        if (($sid = $list->string('serviceCategoryId')) !== null) {
            $query->where('service_requests.service_category_id', $sid);
        }
        foreach (['dateFrom' => '>=', 'dateTo' => '<='] as $param => $op) {
            $v = $list->string($param);
            if ($v === null) {
                continue;
            }
            if (! BusinessDate::isIsoDate($v)) {
                throw ValidationException::withMessages([$param => ['Use the format yyyy-MM-dd.']]);
            }
            $query->whereNotNull('events.date')->where('events.date', $op, $v);
        }
        if ($list->bool('overdueInvitations') === true) {
            // Invitations arrive in M2: no service request has overdue ones yet.
            $query->whereRaw('1 = 0');
        }
        if ($list->search !== null) {
            $like = EventList::like($list->search);
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('lower(service_requests.reference) like ?', [$like])
                    ->orWhereRaw('lower(events.reference) like ?', [$like])
                    ->orWhereRaw('lower(events.name) like ?', [$like])
                    ->orWhereExists(fn (QueryBuilder $s) => $s->selectRaw('1')->from('service_categories')
                        ->whereColumn('service_categories.id', 'service_requests.service_category_id')
                        ->whereRaw('lower('.EventList::localized('service_categories.name').') like ?', [$like]));
            });
        }

        $key = $list->sort ?? 'eventDate';
        if (! array_key_exists($key, self::SORTS)) {
            throw ValidationException::withMessages(['sort' => ['Sort by one of: '.implode(', ', array_keys(self::SORTS)).'.']]);
        }
        $dir = $list->string('dir') !== null ? $list->dir : 'asc';
        match ($key) {
            'categoryName' => $query->orderBy(DB::table('service_categories')->selectRaw(EventList::localized('service_categories.name'))->whereColumn('service_categories.id', 'service_requests.service_category_id')->limit(1), $dir),
            'executive' => $query->orderBy(DB::table('users')->select('name')->whereColumn('users.id', 'events.assigned_executive_id')->limit(1), $dir),
            'overdueInvitations' => null,
            'eventDate' => DB::getDriverName() === 'pgsql'
                ? $query->orderByRaw("events.date {$dir} nulls last")
                : $query->orderByRaw("events.date is null, events.date {$dir}"),
            default => $query->orderBy((string) self::SORTS[$key], $dir),
        };
        $query->orderBy('events.reference')->orderBy('service_requests.sort_order')->orderBy('service_requests.id');

        /** @var LengthAwarePaginator<int, ServiceRequest> $page */
        $page = $list->paginate($query);

        return $page;
    }
}
