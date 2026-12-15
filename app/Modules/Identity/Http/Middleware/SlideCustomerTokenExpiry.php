<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\PersonalAccessToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Design § 2: mobile tokens have a 60-day sliding expiry. Each authenticated
 * request moves `expires_at` forward, at most once a day to spare writes.
 */
final class SlideCustomerTokenExpiry
{
    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->user('customer');
        if ($account instanceof CustomerAccount) {
            $token = $account->currentAccessToken();
            /** @var int $days */
            $days = config('catapp.customer_tokens.ttl_days');
            $target = Carbon::now()->addDays($days);
            if ($token instanceof PersonalAccessToken && ($token->expires_at === null || $token->expires_at->lt($target->copy()->subDay()))) {
                $token->forceFill(['expires_at' => $target])->save();
            }
        }

        return $next($request);
    }
}
