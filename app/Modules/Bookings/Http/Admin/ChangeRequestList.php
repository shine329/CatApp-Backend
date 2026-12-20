<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Http\Admin;

use App\Modules\Bookings\Domain\ChangeRequestStatus;
use App\Modules\Bookings\Domain\ChangeRequestType;
use App\Modules\Bookings\Models\BookingChangeRequest;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

/**
 * `GET /admin/booking-change-requests` (M3 spec § 4.3): customer change
 * requests on bookings of the events the viewer can see. Filters
 * `status[]` (submitted, in_review, approved, declined), `type`,
 * `bookingId`, `eventId`; search over booking reference, event name /
 * reference and customer name; default sort `createdAt desc`.
 *
 * Row = `ChangeRequest` + `{bookingReference, bookingStatus, bookingVersion,
 * eventId, eventReference, eventName, customerName, serviceCategoryId,
 * serviceName, partnerId, partnerName}`. `bookingVersion` is what the
 * start-review / decision calls send in `If-Unmodified-Since-Version`.
 */
final class ChangeRequestList
{
    public function __construct(private readonly EventVisibility $visibility) {}

    /** @return array{0: LengthAwarePaginator<int, mixed>, 1: list<array<string, mixed>>} */
    public function paginate(ListQuery $q, User $viewer): array
    {
        $query = BookingChangeRequest::query()
            ->select([
                'booking_change_requests.*',
                'bookings.reference as b_reference', 'bookings.status as b_status', 'bookings.version as b_version',
                'bookings.service_category_id as b_service', 'bookings.partner_id as b_partner',
                'events.id as e_id', 'events.reference as e_reference', 'events.name as e_name',
                'customers.name as c_name', 'service_partners.business_name as p_name',
            ])
            ->join('bookings', 'bookings.id', '=', 'booking_change_requests.booking_id')
            ->join('events', 'events.id', '=', 'bookings.event_id')
            ->leftJoin('customers', 'customers.id', '=', 'bookings.customer_id')
            ->leftJoin('service_partners', 'service_partners.id', '=', 'bookings.partner_id');
        $this->visibility->scope($query, $viewer);

        if (($statuses = $q->list('status')) !== []) {
            foreach ($statuses as $s) {
                if (ChangeRequestStatus::tryFrom($s) === null) {
                    throw ValidationException::withMessages(['status' => ['Unknown status.']]);
                }
            }
            $query->whereIn('booking_change_requests.status', $statuses);
        }
        if (($type = $q->string('type')) !== null) {
            if (ChangeRequestType::tryFrom($type) === null) {
                throw ValidationException::withMessages(['type' => ['Unknown type.']]);
            }
            $query->where('booking_change_requests.type', $type);
        }
        foreach (['bookingId' => 'bookings.id', 'eventId' => 'bookings.event_id'] as $param => $column) {
            if (($v = $q->string($param)) !== null) {
                $query->where($column, strtolower($v));
            }
        }
        if ($q->search !== null) {
            $term = '%'.mb_strtolower(str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q->search)).'%';
            $query->where(fn ($w) => $w->whereRaw('lower(bookings.reference) like ?', [$term])
                ->orWhereRaw('lower(events.name) like ?', [$term])
                ->orWhereRaw('lower(events.reference) like ?', [$term])
                ->orWhereRaw('lower(customers.name) like ?', [$term]));
        }
        $q->applySort($query, [
            'createdAt' => 'booking_change_requests.created_at',
            'updatedAt' => 'booking_change_requests.updated_at',
            'status' => 'booking_change_requests.status',
            'bookingReference' => 'bookings.reference',
        ], 'booking_change_requests.created_at', 'desc');
        $query->orderBy('booking_change_requests.id');

        $page = $q->paginate($query);
        /** @var list<BookingChangeRequest> $items */
        $items = array_values($page->items());
        $services = CatalogNames::services(array_map(fn (BookingChangeRequest $c): string => (string) $c->getAttribute('b_service'), $items));

        $rows = [];
        foreach ($items as $c) {
            $service = (string) $c->getAttribute('b_service');
            $rows[] = BookingPresenter::changeRequest($c) + [
                'bookingReference' => (string) $c->getAttribute('b_reference'),
                'bookingStatus' => (string) $c->getAttribute('b_status'),
                'bookingVersion' => (int) $c->getAttribute('b_version'),
                'eventId' => (string) $c->getAttribute('e_id'),
                'eventReference' => (string) $c->getAttribute('e_reference'),
                'eventName' => (string) $c->getAttribute('e_name'),
                'customerName' => (string) $c->getAttribute('c_name'),
                'serviceCategoryId' => $service,
                'serviceName' => $services[$service] ?? $service,
                'partnerId' => (string) $c->getAttribute('b_partner'),
                'partnerName' => (string) $c->getAttribute('p_name'),
            ];
        }

        return [$page, $rows];
    }
}
