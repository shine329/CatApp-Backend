<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Support\BookingAccess;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Concurrency\VersionCheck;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The common start of every staff booking write (M3 spec § 4.1), in the
 * caller's transaction:
 *
 *   1. the booking, locked, if the viewer can see its event (else 404 "Booking not found.");
 *   2. the permission: any of `$permissions`, or the booking's executive when
 *      `$executiveAllowed` (assigned-executive exceptions, digest § 11) → 403;
 *   3. `If-Unmodified-Since-Version` (required; 428 missing, 409 stale).
 *
 * Plus the small input readers the actions share (messages per digest § 4.2).
 */
final class StaffBookingWrite
{
    public const FORBIDDEN = 'You do not have permission to do this.';

    public const REASON_REQUIRED = 'A reason is required.';

    public const CLOSED = 'This booking is closed.';

    public const WHOLE_PAISE = 'Amount must be in whole paise.';

    /** @param list<string> $permissions */
    public static function open(Request $request, string $id, User $user, array $permissions, bool $executiveAllowed = false): Booking
    {
        $booking = BookingAccess::forStaff($user, $id, lock: true);
        if (! self::may($booking, $user, $permissions, $executiveAllowed)) {
            throw self::forbidden();
        }
        VersionCheck::assert($request, $booking, required: true);

        return $booking;
    }

    /** @param list<string> $permissions */
    public static function may(Booking $booking, User $user, array $permissions, bool $executiveAllowed = false): bool
    {
        return ($permissions !== [] && $user->hasAnyPermission(...$permissions))
            || ($executiveAllowed && self::isExecutive($booking, $user));
    }

    /** The booking's executive (else the event's) is this user. */
    public static function isExecutive(Booking $booking, User $user): bool
    {
        return BookingEffects::executiveId($booking) === $user->id;
    }

    public static function forbidden(): HttpException
    {
        return new HttpException(403, self::FORBIDDEN);
    }

    /** A required free-text field (trimmed); blank → 422 `$blank`; longer than `$max` → 422. */
    public static function text(mixed $value, string $field, string $blank, int $max = 1000): string
    {
        $text = is_string($value) ? trim($value) : '';
        if ($text === '') {
            throw Errors::invalid([$field => [$blank]], $blank);
        }
        if (mb_strlen($text) > $max) {
            throw Errors::invalid([$field => ["Use at most {$max} characters"]]);
        }

        return $text;
    }

    /** An optional free-text field (trimmed, blank → null). */
    public static function optionalText(mixed $value, string $field, int $max = 1000): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            throw Errors::invalid([$field => ['Send text.']]);
        }
        $text = trim($value);
        if (mb_strlen($text) > $max) {
            throw Errors::invalid([$field => ["Use at most {$max} characters"]]);
        }

        return $text !== '' ? $text : null;
    }

    /** A JSON boolean; anything else → 422 `$message`. */
    public static function bool(mixed $value, string $field, string $message): bool
    {
        if (! is_bool($value)) {
            throw Errors::invalid([$field => [$message]], $message);
        }

        return $value;
    }

    /** Whole paise (an integer); anything else → 422 "Amount must be in whole paise.". */
    public static function paise(mixed $value, string $field): int
    {
        if (! is_int($value)) {
            throw Errors::invalid([$field => [self::WHOLE_PAISE]], self::WHOLE_PAISE);
        }

        return $value;
    }

    /** Today in the business time zone (IST). */
    public static function today(): string
    {
        return BusinessDate::today();
    }
}
