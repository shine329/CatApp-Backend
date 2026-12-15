<?php

declare(strict_types=1);

namespace App\Modules\Events\Support;

use App\Modules\Customers\Actions\LinkCustomerAccount;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\CustomerAccount;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `/app` event access (spec § 6.6): owner-only in M1. The owner is the CRM
 * customer linked to the signed-in account; anything else is
 * `404 "Event not found."`.
 */
final class AppEventAccess
{
    public function __construct(private readonly LinkCustomerAccount $link) {}

    public function customer(CustomerAccount $account): ?Customer
    {
        return ($this->link)($account);
    }

    public function findOrFail(CustomerAccount $account, string $id, bool $lock = false): Event
    {
        $customer = $this->customer($account);
        $event = $customer === null || strlen($id) !== 26 ? null : Event::query()
            ->whereKey($id)
            ->where('customer_id', $customer->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
        if ($event === null) {
            throw new HttpException(404, Event::NOT_FOUND);
        }

        return $event;
    }

    /** The owner of a found event (always linked: findOrFail checked it). */
    public function owner(CustomerAccount $account): Customer
    {
        $customer = $this->customer($account);
        if ($customer === null) {
            throw new HttpException(404, Event::NOT_FOUND);
        }

        return $customer;
    }
}
