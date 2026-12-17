<?php

declare(strict_types=1);

namespace App\Modules\Quotations;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Quotations\Console\ExpireQuotationsCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Quotations module wiring (M2): partner workspace, quotation review, pricing
 * and commission rules. Registers `quotations:expire`, daily at 00:10 IST.
 */
final class QuotationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ExpireQuotationsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('quotations:expire')
                ->dailyAt('00:10')
                ->timezone(BusinessDate::TIMEZONE)
                ->withoutOverlapping()
                ->onOneServer();
        });
    }
}
