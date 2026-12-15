<?php

declare(strict_types=1);

namespace App\Modules\Identity\Support;

use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Revokes console sessions at once (design § 7, spec § 5.3 / § 7.3).
 *
 * Two layers, so revocation holds whatever the session driver:
 *  1. `users.session_generation` is bumped. A session stores the value it was
 *     started with (`CompleteConsoleLogin`); `EnsureActiveConsoleUser` ends
 *     any session whose value no longer matches.
 *  2. With the `database` driver, the users' rows in `sessions` are deleted
 *     too, so the cookie no longer maps to any session data.
 *
 * Call inside the Action's transaction: both writes commit or roll back with it.
 */
final class ConsoleSessions
{
    public const SESSION_KEY = 'console.session_generation';

    /** @param list<string> $userIds */
    public static function revoke(array $userIds): void
    {
        if ($userIds === []) {
            return;
        }

        // Query-builder update: no model events, so `version` is not bumped.
        DB::table('users')->whereIn('id', $userIds)->increment('session_generation');

        if (config('session.driver') === 'database') {
            /** @var string|null $connection */
            $connection = config('session.connection');
            /** @var string $table */
            $table = config('session.table', 'sessions');
            DB::connection($connection)->table($table)->whereIn('user_id', $userIds)->delete();
        }
    }

    /** Remember the user's current generation in the new session. */
    public static function stamp(Request $request, User $user): void
    {
        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, (int) $user->session_generation);
        }
    }

    /**
     * False when the session was started before the user's sessions were
     * revoked. A session without a stamp (signed in before M1) counts as
     * generation 0.
     */
    public static function isCurrent(Request $request, User $user): bool
    {
        if (! $request->hasSession()) {
            return true;
        }

        $stamped = $request->session()->get(self::SESSION_KEY, 0);

        return is_int($stamped) && $stamped === (int) $user->session_generation;
    }
}
