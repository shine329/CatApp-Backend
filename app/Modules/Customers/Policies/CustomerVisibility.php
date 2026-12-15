<?php

declare(strict_types=1);

namespace App\Modules\Customers\Policies;

use App\Modules\Customers\Domain\CustomerEventScope;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `customerVisibilityFilter` (M1 spec § 1.6, mock `people.ts`): `events.view.all`
 * or `customers.manage` see every customer; anyone else sees customers with an
 * event they can see, or assigned to them. Out-of-scope records are 404.
 */
final class CustomerVisibility
{
    public const NOT_FOUND = 'Customer not found.';

    public function __construct(private readonly CustomerEventScope $events) {}

    public function seesAll(User $user): bool
    {
        return $user->hasAnyPermission('events.view.all', 'customers.manage');
    }

    public function canSeeContact(User $user): bool
    {
        return $user->hasAnyPermission('customers.contact.view');
    }

    /**
     * @template TQuery of Builder<Customer>
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public function scope(Builder $query, User $user): Builder
    {
        if ($this->seesAll($user)) {
            return $query;
        }

        $query->where(function (Builder $q) use ($user): void {
            $q->where('customers.assigned_executive_id', $user->id)
                ->orWhereIn('customers.id', $this->events->customerIdsWithVisibleEvents($user));
        });

        return $query;
    }

    public function canSee(Customer $customer, User $user): bool
    {
        if ($this->seesAll($user) || $customer->assigned_executive_id === $user->id) {
            return true;
        }

        return $this->scope(Customer::query()->whereKey($customer->id), $user)->exists();
    }

    /** Loads a visible customer or fails with 404 "Customer not found.". */
    public function findOrFail(string $id, User $user): Customer
    {
        $customer = Customer::query()->find($id);
        if ($customer === null || ! $this->canSee($customer, $user)) {
            throw new HttpException(404, self::NOT_FOUND);
        }

        return $customer;
    }
}
