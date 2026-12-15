<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\ConsoleSessions;
use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Models\ServicePartner;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after `auth:staff` / `auth:partner`. Ends the session at once (design
 * § 7) when:
 *   - the user is no longer active (suspended after signing in);
 *   - the user's sessions were revoked after this one started (password or MFA
 *     reset, partner suspension: `ConsoleSessions`);
 *   - a partner user's partner is no longer active (spec § 5.3, belt and
 *     braces next to the session revocation done by the verification action).
 * Then checks the user belongs to the surface's workspace.
 *
 * `->middleware('console.active:internal')` or `console.active:partner`;
 * without a parameter, either workspace.
 */
final class EnsureActiveConsoleUser
{
    public function handle(Request $request, Closure $next, ?string $workspace = null): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            abort(401, 'Unauthenticated.');
        }

        if ($user->status !== UserStatus::Active
            || ! ConsoleSessions::isCurrent($request, $user)
            || ($user->isPartnerUser() && ! self::partnerIsActive($user))) {
            Auth::guard($user->workspace->guard())->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
            }
            abort(401, 'Your session has ended. Sign in again.');
        }

        if ($workspace !== null && $user->workspace !== Workspace::from($workspace)) {
            abort(403, 'This workspace is not available to your account.');
        }

        if ($user->last_active_at === null || $user->last_active_at->lt(Carbon::now()->subMinutes(5))) {
            $user->forceFill(['last_active_at' => Carbon::now()])->saveQuietly();
        }

        return $next($request);
    }

    private static function partnerIsActive(User $user): bool
    {
        if ($user->partner_id === null) {
            return false;
        }

        return ServicePartner::query()
            ->whereKey($user->partner_id)
            ->where('account_status', AccountStatus::Active->value)
            ->exists();
    }
}
