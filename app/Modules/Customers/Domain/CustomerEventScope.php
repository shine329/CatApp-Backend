<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Query\Builder;

/**
 * The event half of `customerVisibilityFilter` (M1 spec § 1.6): a staff user
 * without `events.view.all` / `customers.manage` sees the customers that have
 * at least one event they can see (`canSeeEvent`), plus those assigned to them.
 *
 * The Customers module cannot read `events` itself (the Events module owns it),
 * so it asks this port. `NoCustomerEventScope` is bound by default and matches
 * nothing; the Events module rebinds this interface in its own service provider
 * (`$this->app->bind(CustomerEventScope::class, ...)`).
 */
interface CustomerEventScope
{
    /**
     * A query selecting exactly one column: ids of customers having at least
     * one event `$user` can see. Used as `whereIn('customers.id', <query>)`.
     */
    public function customerIdsWithVisibleEvents(User $user): Builder;
}
