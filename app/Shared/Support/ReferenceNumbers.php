<?php

declare(strict_types=1);

namespace App\Shared\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Human references such as `EVT-2026-0044` (design § 6): per-prefix,
 * per-year sequences in `reference_sequences`, allocated under a row lock so
 * concurrent requests never share a number. Gaps (from rolled-back
 * creates) are acceptable.
 */
final class ReferenceNumbers
{
    public static function next(string $prefix, ?Carbon $at = null, int $pad = 4): string
    {
        // The year is the business (IST) year (M1 decision 4), whatever timezone `$at` carries.
        $year = (int) ($at?->copy() ?? Carbon::now())->setTimezone('Asia/Kolkata')->format('Y');

        $number = DB::transaction(function () use ($prefix, $year): int {
            // insertOrIgnore makes the first allocation of a year safe under concurrency.
            DB::table('reference_sequences')->insertOrIgnore(['prefix' => $prefix, 'year' => $year, 'last_number' => 0]);
            $row = DB::table('reference_sequences')
                ->where('prefix', $prefix)
                ->where('year', $year)
                ->lockForUpdate()
                ->first();
            if ($row === null) {
                throw new \RuntimeException("Reference sequence {$prefix}/{$year} is missing.");
            }

            $next = (int) $row->last_number + 1;
            DB::table('reference_sequences')->where('prefix', $prefix)->where('year', $year)->update(['last_number' => $next]);

            return $next;
        });

        return sprintf('%s-%d-%s', $prefix, $year, str_pad((string) $number, $pad, '0', STR_PAD_LEFT));
    }
}
