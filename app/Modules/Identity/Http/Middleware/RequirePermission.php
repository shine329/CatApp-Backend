<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `->middleware('permission:a,b')`: passes when the signed-in console user
 * holds ANY of the listed permissions (`requirePerm`, console server/core.ts).
 */
final class RequirePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->hasAnyPermission(...$permissions)) {
            abort(403, 'You do not have permission to do this.');
        }

        return $next($request);
    }
}
