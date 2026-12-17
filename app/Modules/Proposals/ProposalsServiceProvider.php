<?php

declare(strict_types=1);

namespace App\Modules\Proposals;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Proposals\Console\ExpireProposalsCommand;
use App\Modules\Proposals\Console\ExpiringRemindersCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Proposals module wiring (M2): proposals, customer decisions and app offers.
 * Schedules (spec § 7.5, IST): `proposals:expire` daily 00:01,
 * `proposals:expiring-reminders` daily 09:00.
 */
final class ProposalsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ExpireProposalsCommand::class, ExpiringRemindersCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('proposals:expire')
                ->dailyAt('00:01')
                ->timezone(BusinessDate::TIMEZONE)
                ->withoutOverlapping()
                ->onOneServer();
            $schedule->command('proposals:expiring-reminders')
                ->dailyAt('09:00')
                ->timezone(BusinessDate::TIMEZONE)
                ->withoutOverlapping()
                ->onOneServer();
        });
    }
}
