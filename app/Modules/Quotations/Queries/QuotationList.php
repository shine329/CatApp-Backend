<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Queries;

use App\Modules\Events\Queries\EventList;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\Quotation;
use App\Shared\Http\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * `GET /admin/quotations` (console `QuotationQuery`, mock `listQuotations`,
 * spec § 4.4): quotations with at least one version on events the caller
 * can see. Filters `status[]`, `eventId`, `partnerId`, `serviceCategoryId`,
 * `mine` (event assigned to the caller); search over reference, partner,
 * event name/reference, service and package name. Default `submittedAt desc`.
 */
final class QuotationList
{
    private const SORTS = [
        'reference' => 'quotations.reference',
        'status' => 'quotations.status',
        'submittedAt' => 'quotations.submitted_at',
        'updatedAt' => 'quotations.updated_at',
        'eventReference' => 'events.reference',
        'eventName' => 'events.name',
        'eventDate' => 'events.date',
        'partnerName' => 'service_partners.business_name',
    ];

    public function __construct(private readonly EventVisibility $visibility) {}

    /** @return LengthAwarePaginator<int, Quotation> */
    public function paginate(ListQuery $list, User $viewer): LengthAwarePaginator
    {
        $query = Quotation::query()
            ->select('quotations.*')
            ->join('events', 'events.id', '=', 'quotations.event_id')
            ->join('service_partners', 'service_partners.id', '=', 'quotations.partner_id')
            ->where('quotations.current_version', '>', 0)
            ->with(['event.executive']);
        $this->visibility->scope($query, $viewer);

        $statuses = $list->list('status');
        foreach ($statuses as $s) {
            if (QuotationStatus::tryFrom($s) === null) {
                throw ValidationException::withMessages(['status' => ["Unknown value: {$s}."]]);
            }
        }
        if ($statuses !== []) {
            $query->whereIn('quotations.status', $statuses);
        }
        foreach (['eventId' => 'quotations.event_id', 'partnerId' => 'quotations.partner_id', 'serviceCategoryId' => 'quotations.service_category_id'] as $param => $column) {
            if (($v = $list->string($param)) !== null) {
                $query->where($column, $v);
            }
        }
        if ($list->bool('mine') === true) {
            $query->where('events.assigned_executive_id', $viewer->id);
        }

        if ($list->search !== null) {
            $like = EventList::like($list->search);
            $package = DB::getDriverName() === 'pgsql' ? "lower(v.content->>'packageName')" : "lower(json_extract(v.content, '$.packageName'))";
            $query->where(function (Builder $q) use ($like, $package): void {
                $q->whereRaw('lower(quotations.reference) like ?', [$like])
                    ->orWhereRaw('lower(service_partners.business_name) like ?', [$like])
                    ->orWhereRaw('lower(events.name) like ?', [$like])
                    ->orWhereRaw('lower(events.reference) like ?', [$like])
                    ->orWhereExists(fn (QueryBuilder $s) => $s->selectRaw('1')->from('service_categories')
                        ->whereColumn('service_categories.id', 'quotations.service_category_id')
                        ->whereRaw('lower('.EventList::localized('service_categories.name').') like ?', [$like]))
                    ->orWhereExists(fn (QueryBuilder $s) => $s->selectRaw('1')->from('quotation_versions as v')
                        ->whereColumn('v.quotation_id', 'quotations.id')
                        ->whereColumn('v.version', 'quotations.current_version')
                        ->whereRaw("{$package} like ?", [$like]));
            });
        }

        $key = $list->sort ?? 'submittedAt';
        if (! array_key_exists($key, self::SORTS)) {
            throw ValidationException::withMessages(['sort' => ['Sort by one of: '.implode(', ', array_keys(self::SORTS)).'.']]);
        }
        $dir = $list->string('dir') !== null ? $list->dir : 'desc';
        $column = self::SORTS[$key];
        if (DB::getDriverName() === 'pgsql') {
            $query->orderByRaw("{$column} {$dir} nulls last");
        } else {
            $query->orderBy($column, $dir);
        }
        $query->orderBy('quotations.id');

        /** @var LengthAwarePaginator<int, Quotation> $page */
        $page = $list->paginate($query);

        return $page;
    }
}
