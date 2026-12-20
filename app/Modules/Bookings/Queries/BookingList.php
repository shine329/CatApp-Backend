<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Queries;

use App\Modules\Bookings\Http\Admin\BookingPresenter;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Events\Queries\EventList;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

/**
 * `GET /admin/bookings` (mock `listBookings`, spec § 4.3): bookings of the
 * events the viewer can see. Filters `status[]`, `eventId`, `partnerId`,
 * `serviceCategoryId`, `dateFrom`, `dateTo` (service date, inclusive),
 * `executiveId` (the booking's executive, else the event's); search over
 * booking reference, event name / reference, customer, partner and service
 * names; default sort `serviceDate asc` (undated last).
 */
final class BookingList
{
    public function __construct(private readonly EventVisibility $visibility) {}

    /**
     * @return array{0: LengthAwarePaginator<int, mixed>, 1: list<array<string, mixed>>}
     */
    public function paginate(ListQuery $q, User $viewer): array
    {
        $query = Booking::query()
            ->select('bookings.*')
            ->join('events', 'events.id', '=', 'bookings.event_id')
            ->leftJoin('customers', 'customers.id', '=', 'bookings.customer_id')
            ->leftJoin('service_partners', 'service_partners.id', '=', 'bookings.partner_id')
            ->leftJoin('service_categories', 'service_categories.id', '=', 'bookings.service_category_id');
        $this->visibility->scope($query, $viewer);

        if (($statuses = $q->list('status')) !== []) {
            $query->whereIn('bookings.status', $statuses);
        }
        foreach (['eventId' => 'bookings.event_id', 'partnerId' => 'bookings.partner_id'] as $param => $column) {
            if (($v = $q->string($param)) !== null) {
                $query->where($column, strtolower($v));
            }
        }
        if (($v = $q->string('serviceCategoryId')) !== null) {
            $query->where('bookings.service_category_id', $v);
        }
        if (($from = self::date($q, 'dateFrom')) !== null) {
            $query->whereDate('bookings.service_date', '>=', $from);
        }
        if (($to = self::date($q, 'dateTo')) !== null) {
            $query->whereDate('bookings.service_date', '<=', $to);
        }
        if (($exec = $q->string('executiveId')) !== null) {
            $exec = strtolower($exec);
            $query->where(fn ($w) => $w->where('bookings.assigned_executive_id', $exec)
                ->orWhere(fn ($x) => $x->whereNull('bookings.assigned_executive_id')->where('events.assigned_executive_id', $exec)));
        }
        if ($q->search !== null) {
            $term = '%'.mb_strtolower(str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q->search)).'%';
            $query->where(fn ($w) => $w->whereRaw('lower(bookings.reference) like ?', [$term])
                ->orWhereRaw('lower(events.name) like ?', [$term])
                ->orWhereRaw('lower(events.reference) like ?', [$term])
                ->orWhereRaw('lower(customers.name) like ?', [$term])
                ->orWhereRaw('lower(service_partners.business_name) like ?', [$term])
                ->orWhereRaw('lower('.EventList::localized('service_categories.name').') like ?', [$term]));
        }
        if ($q->sort === null || $q->sort === 'serviceDate') {
            $dir = $q->sort === null ? 'asc' : $q->dir;
            $query->orderByRaw('bookings.service_date '.($dir === 'desc' ? 'desc' : 'asc').' nulls last');
        } else {
            $q->applySort($query, [
                'reference' => 'bookings.reference',
                'status' => 'bookings.status',
                'agreedAmount' => 'bookings.agreed_amount',
                'createdAt' => 'bookings.created_at',
                'updatedAt' => 'bookings.updated_at',
                'eventName' => 'events.name',
                'partnerName' => 'service_partners.business_name',
            ], 'bookings.service_date', 'asc');
        }
        $query->orderBy('bookings.reference')->orderBy('bookings.id');

        $page = $q->paginate($query);
        /** @var list<Booking> $items */
        $items = array_values($page->items());

        return [$page, BookingPresenter::rows($items, $viewer)];
    }

    private static function date(ListQuery $q, string $param): ?string
    {
        $v = $q->string($param);
        if ($v === null) {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1 || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw ValidationException::withMessages([$param => ['Use a date like 2026-12-31.']]);
        }

        return $v;
    }
}
