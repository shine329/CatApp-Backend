<?php

declare(strict_types=1);

namespace App\Modules\Sourcing;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Sourcing\Console\ExpireInvitationsCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Sourcing module wiring (M2): invitations, eligibility, partner
 * availability, and the invitation expiry job (every 5 minutes, IST).
 */
final class SourcingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ExpireInvitationsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('sourcing:expire-invitations')
                ->everyFiveMinutes()
                ->timezone(BusinessDate::TIMEZONE)
                ->withoutOverlapping()
                ->onOneServer();
        });
    }
}
