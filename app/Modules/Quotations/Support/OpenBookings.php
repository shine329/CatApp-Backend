<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use Illuminate\Support\Facades\DB;

/**
 * Whether a quotation is part of a live acceptance: an unreleased
 * `accepted_lines` row (M2; in M3 an active booking). Such a quotation
 * cannot be revised, withdrawn or expired (mock booking checks).
 */
final class OpenBookings
{
    public const MESSAGE = 'This quotation is part of a booking. Contact CatApp to change a confirmed booking.';

    public static function exist(string $quotationId): bool
    {
        return DB::table('accepted_lines')
            ->where('quotation_id', $quotationId)
            ->whereNull('released_at')
            ->exists();
    }
}
