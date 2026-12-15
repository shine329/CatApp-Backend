<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Console;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Actions\AttemptConsoleLogin;
use App\Modules\Identity\Actions\VerifyConsoleMfa;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Concurrency\VersionCheck;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Console sign-in (Sanctum SPA cookie session). Flow:
 *   GET /sanctum/csrf-cookie → POST /api/v1/auth/login → (POST /auth/mfa/verify)
 *   → GET /auth/me. Mutating calls send X-XSRF-TOKEN.
 */
final class AuthController
{
    public function login(Request $request, AttemptConsoleLogin $attempt): JsonResponse
    {
        $input = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        return ApiResponse::data($attempt($input['email'], $input['password'], $request->ip()));
    }

    public function verifyMfa(Request $request, VerifyConsoleMfa $verify): JsonResponse
    {
        $input = $request->validate([
            'challengeId' => ['required', 'string', 'max:64'],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ]);

        $verify($input['challengeId'], $input['code']);

        return ApiResponse::data(['mfaRequired' => false]);
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::data(new AuthContextResource($this->user($request)));
    }

    /** `PATCH /auth/me` — own name/title; optional If-Unmodified-Since-Version. */
    public function updateMe(Request $request): JsonResponse
    {
        $user = $this->user($request);
        VersionCheck::assert($request, $user);

        $input = $request->validate([
            'name' => ['sometimes', 'string', 'min:1', 'max:120'],
            'title' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        $before = ['name' => $user->name, 'title' => $user->title];
        $user->fill($input)->save();
        Audit::record('user.profile_updated', $user, before: $before, after: ['name' => $user->name, 'title' => $user->title], entityLabel: $user->email);

        return ApiResponse::data(new UserResource($user->refresh()));
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $this->user($request);
        Audit::record('auth.logout', $user, entityLabel: $user->email);

        foreach (['staff', 'partner'] as $guard) {
            if (Auth::guard($guard)->check()) {
                Auth::guard($guard)->logout();
            }
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return ApiResponse::noContent();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
