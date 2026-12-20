<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Everything the customer screens need from the Events module (and later
 * Bookings, Finance, Comms), behind one port so the Customers module never
 * reads their tables directly. `NoCustomerEvents` is bound by default; the
 * Events module rebinds this interface in its own service provider.
 *
 * @phpstan-type Summary array{eventCount: int, activeEvents: int, bookedValue: int}
 * @phpstan-type MoveCounts array{events: int, bookings: int, payments: int, tickets: int, conversations: int}
 */
interface CustomerEvents
{
    /**
     * `CustomerRow` figures (M1 spec § 4.3): `eventCount` = all events of the
     * customer including staff drafts, excluding customer-created drafts;
     * `activeEvents` = not cancelled, not closed, not draft; `bookedValue` =
     * Σ agreed amount (paise) of non-cancelled bookings. Missing ids mean zero.
     *
     * @param  list<string>  $customerIds
     * @return array<string, Summary>
     */
    public function summaries(array $customerIds): array;

    /**
     * Orders the customer list by `eventCount`, `activeEvents` or `bookedValue`.
     *
     * @param  Builder<Customer>  $query
     * @param  'eventCount'|'activeEvents'|'bookedValue'  $metric
     * @param  'asc'|'desc'  $direction
     */
    public function orderByMetric(Builder $query, string $metric, string $direction): void;

    /**
     * `EventRow`s of the customer's events that `$viewer` can see, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function eventRows(Customer $customer, User $viewer): array;

    /**
     * Staff `BookingRow`s of the customer's bookings on events `$viewer` can
     * see, by service date (M3).
     *
     * @return list<array<string, mixed>>
     */
    public function bookingRows(Customer $customer, User $viewer): array;

    /**
     * `ActivityEntry`s for the customer detail: entries of the events `$viewer`
     * can see plus entries whose subject is the customer, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function activity(Customer $customer, User $viewer, int $limit): array;

    /** Writes an internal activity entry whose subject is the customer (no event). */
    public function recordCustomerActivity(Customer $customer, string $title, ?string $detail, User $actor): void;

    /**
     * Merge support: re-points every record of `$source` (events, bookings,
     * payments, tickets, conversations, invoices, refunds) to `$target`, inside
     * the caller's transaction, and returns how many rows moved per kind.
     *
     * @return MoveCounts
     */
    public function moveToCustomer(Customer $source, Customer $target): array;
}
