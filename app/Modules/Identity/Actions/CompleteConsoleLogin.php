<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\ConsoleSessions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/** Starts the console session on the guard that matches the user's workspace. */
final class CompleteConsoleLogin
{
    public function __invoke(User $user, bool $viaMfa): void
    {
        $guard = $user->workspace->guard();

        // Never leave the other console guard signed in on the same session.
        $other = $user->workspace === Workspace::Internal ? 'partner' : 'staff';
        if (Auth::guard($other)->check()) {
            Auth::guard($other)->logout();
        }

        Auth::guard($guard)->login($user);

        $request = request();
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }
        // Sessions revoked later (password/MFA reset, partner suspension) stop matching.
        ConsoleSessions::stamp($request, $user);

        $user->forceFill(['last_active_at' => Carbon::now()])->saveQuietly();

        Audit::record('auth.login', $user, after: ['guard' => $guard, 'mfa' => $viaMfa], actor: $user, entityLabel: $user->email);
    }
}
