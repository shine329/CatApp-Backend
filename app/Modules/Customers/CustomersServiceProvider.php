<?php

declare(strict_types=1);

namespace App\Modules\Customers;

use App\Modules\Customers\Domain\CustomerEvents;
use App\Modules\Customers\Domain\CustomerEventScope;
use App\Modules\Customers\Domain\NoCustomerEvents;
use App\Modules\Customers\Domain\NoCustomerEventScope;
use Illuminate\Support\ServiceProvider;

/**
 * Customers module bindings. The two ports to the Events module get "no
 * events" defaults through `bindIf`, so the Events module's provider can bind
 * the real implementations with `bind()` whether it registers before or after
 * this provider:
 *
 *   - CustomerEventScope: customers reachable through events the user can see (§ 1.6);
 *   - CustomerEvents: row figures, event rows, activity, and merge moves (§ 4.3).
 */
final class CustomersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bindIf(CustomerEventScope::class, NoCustomerEventScope::class);
        $this->app->bindIf(CustomerEvents::class, NoCustomerEvents::class);
    }
}
