<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

use Illuminate\Support\Carbon;

/** IST is the business time zone (spec § 1.5): `today` is the calendar date in Asia/Kolkata. */
final class BusinessDate
{
    public const TIMEZONE = 'Asia/Kolkata';

    public static function today(): string
    {
        return Carbon::now(self::TIMEZONE)->toDateString();
    }

    /** IST calendar date of an instant. */
    public static function of(Carbon $instant): string
    {
        return $instant->copy()->setTimezone(self::TIMEZONE)->toDateString();
    }

    /** Whole days from `$from` to `$to` (both `yyyy-MM-dd`), console `daysBetween`. */
    public static function daysBetween(string $from, string $to): int
    {
        $a = Carbon::createFromFormat('!Y-m-d', $from, 'UTC');
        $b = Carbon::createFromFormat('!Y-m-d', $to, 'UTC');
        if ($a === null || $b === null) {
            return 0;
        }

        return (int) round(($b->getTimestamp() - $a->getTimestamp()) / 86400);
    }

    public static function isIsoDate(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d !== false && $d->format('Y-m-d') === $value;
    }

    public static function isTime(mixed $value): bool
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }
}
