<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Default `CustomerEvents` while no Events module is installed: customers have
 * no events, bookings or activity. The Events module replaces this binding.
 */
final class NoCustomerEvents implements CustomerEvents
{
    public function summaries(array $customerIds): array
    {
        return [];
    }

    public function orderByMetric(Builder $query, string $metric, string $direction): void
    {
        // Every customer has the same (zero) figures; the caller's tie-breaker orders them.
    }

    public function eventRows(Customer $customer, User $viewer): array
    {
        return [];
    }

    public function bookingRows(Customer $customer, User $viewer): array
    {
        return [];
    }

    public function activity(Customer $customer, User $viewer, int $limit): array
    {
        return [];
    }

    public function recordCustomerActivity(Customer $customer, string $title, ?string $detail, User $actor): void {}

    public function moveToCustomer(Customer $source, Customer $target): array
    {
        return ['events' => 0, 'bookings' => 0, 'payments' => 0, 'tickets' => 0, 'conversations' => 0];
    }
}
