<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Queries;

use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Http\Admin\ProposalPresenter;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Models\ProposalVersion;
use App\Shared\Http\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * `GET /admin/proposals` (mock `listProposals`): proposals of the events the
 * viewer can see; filters `status[]`, `eventId`, `mine`; search over
 * reference, event name and customer name; default sort `updatedAt desc`.
 */
final class ProposalList
{
    public function __construct(private readonly EventVisibility $visibility) {}

    /**
     * @return array{0: LengthAwarePaginator<int, mixed>, 1: list<array<string, mixed>>}
     */
    public function paginate(ListQuery $q, User $viewer): array
    {
        $query = Proposal::query()
            ->select('proposals.*')
            ->join('events', 'events.id', '=', 'proposals.event_id')
            ->leftJoin('customers', 'customers.id', '=', 'events.customer_id');
        $this->visibility->scope($query, $viewer);

        if (($statuses = $q->list('status')) !== []) {
            $query->whereIn('proposals.status', $statuses);
        }
        if (($eventId = $q->string('eventId')) !== null) {
            $query->where('proposals.event_id', strtolower($eventId));
        }
        if ($q->bool('mine') === true) {
            $query->where('events.assigned_executive_id', $viewer->id);
        }
        if ($q->search !== null) {
            $term = '%'.mb_strtolower(str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q->search)).'%';
            $query->where(fn ($w) => $w->whereRaw('lower(proposals.reference) like ?', [$term])
                ->orWhereRaw('lower(events.name) like ?', [$term])
                ->orWhereRaw('lower(customers.name) like ?', [$term]));
        }
        $q->applySort($query, [
            'updatedAt' => 'proposals.updated_at',
            'reference' => 'proposals.reference',
            'status' => 'proposals.status',
            'eventName' => 'events.name',
        ], 'proposals.updated_at', 'desc');
        $query->orderBy('proposals.id');

        $page = $q->paginate($query);
        /** @var list<Proposal> $items */
        $items = array_values($page->items());

        return [$page, self::summaries($items)];
    }

    /**
     * Summaries of many proposals with batched lookups.
     *
     * @param  list<Proposal>  $proposals
     * @return list<array<string, mixed>>
     */
    public static function summaries(array $proposals): array
    {
        if ($proposals === []) {
            return [];
        }
        $events = Event::query()->with('executive')->whereIn('id', array_unique(array_map(fn (Proposal $p): string => $p->event_id, $proposals)))->get()->keyBy('id');
        $customers = Customer::query()->whereIn('id', $events->pluck('customer_id')->unique()->all())->pluck('name', 'id');
        $published = ProposalVersion::query()
            ->where(function ($w) use ($proposals): void {
                foreach ($proposals as $p) {
                    if ($p->published_version !== null) {
                        $w->orWhere(fn ($x) => $x->where('proposal_id', $p->id)->where('version', $p->published_version));
                    }
                }
            })
            ->whereIn('proposal_id', array_map(fn (Proposal $p): string => $p->id, $proposals))
            ->get()->keyBy('proposal_id');

        $out = [];
        foreach ($proposals as $p) {
            /** @var Event|null $event */
            $event = $events->get($p->event_id);
            $customerName = $event !== null ? $customers->get($event->customer_id) : null;
            /** @var ProposalVersion|null $row */
            $row = $p->published_version !== null ? $published->get($p->id) : null;
            $out[] = ProposalPresenter::summary($p, $event, is_string($customerName) ? $customerName : null, $event?->executive, $row);
        }

        return $out;
    }
}
