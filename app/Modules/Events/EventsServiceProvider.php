<?php

declare(strict_types=1);

namespace App\Modules\Events;

use App\Modules\Customers\Domain\CustomerEvents;
use App\Modules\Customers\Domain\CustomerEventScope;
use App\Modules\Events\Console\RefreshEventStatusesCommand;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Integration\EventFileAccess;
use App\Modules\Events\Integration\EventsCustomerEvents;
use App\Modules\Events\Integration\EventsCustomerEventScope;
use App\Modules\Files\Domain\LinkedFileAccess;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Events module wiring: the real implementations of the Customers ports
 * (bound with `bind()`, overriding the `bindIf` defaults whatever the
 * provider order), the Files port for customer reads of event files, and
 * the daily status refresh.
 */
final class EventsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CustomerEventScope::class, EventsCustomerEventScope::class);
        $this->app->bind(CustomerEvents::class, EventsCustomerEvents::class);
        $this->app->bind(LinkedFileAccess::class, EventFileAccess::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([RefreshEventStatusesCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('events:refresh-statuses')
                ->dailyAt('00:05')
                ->timezone(BusinessDate::TIMEZONE)
                ->withoutOverlapping()
                ->onOneServer();
        });
    }
}
