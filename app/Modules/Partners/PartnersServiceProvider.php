<?php

declare(strict_types=1);

namespace App\Modules\Partners;

use App\Modules\Partners\Console\GeocodeAreasCommand;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class PartnersServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Self-registration (spec § 5.4): 5 applications per hour per IP.
        RateLimiter::for('partner-applications', fn (Request $r) => Limit::perHour(5)->by('partner-apply:'.$r->ip()));

        if ($this->app->runningInConsole()) {
            $this->commands([GeocodeAreasCommand::class]);
        }
    }
}
