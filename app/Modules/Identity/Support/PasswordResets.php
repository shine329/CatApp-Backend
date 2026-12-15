<?php

declare(strict_types=1);

namespace App\Modules\Identity\Support;

use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Password-reset tokens in M0's `password_reset_tokens (email PK, token,
 * created_at)`: one live token per email, stored as SHA-256, valid for
 * `console.password_reset_ttl_minutes` (60).
 */
final class PasswordResets
{
    private const TABLE = 'password_reset_tokens';

    public static function issue(User $user): string
    {
        $token = SecretTokens::generate();

        DB::table(self::TABLE)->upsert(
            [['email' => $user->email, 'token' => SecretTokens::hash($token), 'created_at' => Carbon::now()]],
            ['email'],
            ['token', 'created_at'],
        );

        return $token;
    }

    /** The user a live token belongs to, or null (unknown or expired). */
    public static function findUser(string $token): ?User
    {
        if (! SecretTokens::looksValid($token)) {
            return null;
        }

        $row = DB::table(self::TABLE)->where('token', SecretTokens::hash($token))->first();
        if ($row === null) {
            return null;
        }

        /** @var int $minutes */
        $minutes = config('console.password_reset_ttl_minutes', 60);
        $created = $row->created_at !== null ? Carbon::parse((string) $row->created_at) : null;
        if ($created === null || $created->lt(Carbon::now()->subMinutes($minutes))) {
            DB::table(self::TABLE)->where('email', $row->email)->delete();

            return null;
        }

        return User::query()->where('email', (string) $row->email)->first();
    }

    public static function forget(User $user): void
    {
        DB::table(self::TABLE)->where('email', $user->email)->delete();
    }

    public static function link(string $token): string
    {
        return config('console.url').'/reset-password?token='.$token;
    }
}
