<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/** Rate limits for the signed-out console account pages (M1 spec § 7.3). */
final class IdentityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Forgot password: 5/min per IP and 3/hour per email (hashed, never logged raw).
        RateLimiter::for('password-forgot', fn (Request $r) => [
            Limit::perMinute(5)->by('forgot-ip:'.$r->ip()),
            Limit::perHour(3)->by('forgot-email:'.hash('sha256', mb_strtolower(trim((string) $r->input('email', ''))))),
        ]);
        RateLimiter::for('password-reset', fn (Request $r) => Limit::perMinute(10)->by('reset-ip:'.$r->ip()));
        RateLimiter::for('invitations', fn (Request $r) => Limit::perMinute(20)->by('invite-ip:'.$r->ip()));
    }
}
