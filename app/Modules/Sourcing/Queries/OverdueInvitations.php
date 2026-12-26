<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Queries;

use App\Modules\Events\Queries\EventList;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Modules\Sourcing\Support\InvitationViews;
use App\Shared\Http\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * `GET /admin/quotation-requests/overdue` (mock `overdueInvitations`, M2
 * spec § 4.2): open invitations (sent, viewed, accepted, clarification
 * requested) past their deadline, on events that are not cancelled and that
 * the caller can see. Rows are `InvitationView` + `eventReference`,
 * `eventName`, `serviceName`; filter `serviceCategoryId`; search over partner name, event reference,
 * event name and service name; default order deadline ascending.
 */
final class OverdueInvitations
{
    private const SORTS = [
        'deadline' => 'quotation_requests.deadline',
        'sentAt' => 'quotation_requests.sent_at',
        'status' => 'quotation_requests.status',
        'partnerName' => 'service_partners.business_name',
        'eventReference' => 'events.reference',
        'eventName' => 'events.name',
        'serviceName' => null,
    ];

    public function __construct(private readonly EventVisibility $visibility) {}

    /** @return array{rows: list<array<string, mixed>>, page: LengthAwarePaginator<int, QuotationRequest>} */
    public function __invoke(ListQuery $list, User $viewer): array
    {
        $query = QuotationRequest::query()
            ->select('quotation_requests.*')
            ->join('events', 'events.id', '=', 'quotation_requests.event_id')
            ->join('service_partners', 'service_partners.id', '=', 'quotation_requests.partner_id')
            ->whereIn('quotation_requests.status', InvitationStatus::openValues())
            ->whereNotNull('quotation_requests.deadline')
            ->where('quotation_requests.deadline', '<', Carbon::now())
            ->whereNull('events.cancelled_at');
        $this->visibility->scope($query, $viewer);
        if (($service = $list->string('serviceCategoryId')) !== null) {
            $query->whereExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('service_requests')
                ->whereColumn('service_requests.id', 'quotation_requests.service_request_id')
                ->where('service_requests.service_category_id', $service));
        }

        $serviceName = DB::table('service_requests')
            ->join('service_categories', 'service_categories.id', '=', 'service_requests.service_category_id')
            ->whereColumn('service_requests.id', 'quotation_requests.service_request_id')
            ->selectRaw(EventList::localized('service_categories.name'))
            ->limit(1);

        if ($list->search !== null) {
            $like = EventList::like($list->search);
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('lower(service_partners.business_name) like ?', [$like])
                    ->orWhereRaw('lower(events.reference) like ?', [$like])
                    ->orWhereRaw('lower(events.name) like ?', [$like])
                    ->orWhereExists(fn (QueryBuilder $s) => $s->selectRaw('1')->from('service_requests')
                        ->join('service_categories', 'service_categories.id', '=', 'service_requests.service_category_id')
                        ->whereColumn('service_requests.id', 'quotation_requests.service_request_id')
                        ->whereRaw('lower('.EventList::localized('service_categories.name').') like ?', [$like]));
            });
        }

        $key = $list->sort ?? 'deadline';
        if (! array_key_exists($key, self::SORTS)) {
            throw ValidationException::withMessages(['sort' => ['Sort by one of: '.implode(', ', array_keys(self::SORTS)).'.']]);
        }
        $dir = $list->string('dir') !== null ? $list->dir : 'asc';
        if ($key === 'serviceName') {
            $query->orderBy($serviceName, $dir);
        } else {
            $query->orderBy((string) self::SORTS[$key], $dir);
        }
        $query->orderBy('quotation_requests.id', $dir);

        /** @var LengthAwarePaginator<int, QuotationRequest> $page */
        $page = $list->paginate($query->with(['event', 'serviceRequest']));
        /** @var list<QuotationRequest> $items */
        $items = $page->items();

        $names = CatalogNames::services(array_map(fn (QuotationRequest $i): string => $i->serviceRequest->service_category_id, $items));
        $views = InvitationViews::present($items);
        $rows = [];
        foreach ($items as $n => $inv) {
            $rows[] = [
                ...$views[$n],
                'eventReference' => $inv->event->reference ?? '',
                'eventName' => $inv->event->name,
                'serviceName' => $names[$inv->serviceRequest->service_category_id] ?? $inv->serviceRequest->service_category_id,
            ];
        }

        return ['rows' => $rows, 'page' => $page];
    }
}
