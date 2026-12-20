<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use Illuminate\Support\Facades\DB;

/**
 * Whether a quotation is part of a live booking (M3): a booking on it that
 * is not cancelled, or an unreleased accepted line not yet turned into a
 * booking. Such a quotation cannot be revised, withdrawn or expired (mock
 * booking checks).
 */
final class OpenBookings
{
    public const MESSAGE = 'This quotation is part of a booking. Contact CatApp to change a confirmed booking.';

    public static function exist(string $quotationId): bool
    {
        return DB::table('bookings')->where('quotation_id', $quotationId)->where('status', '!=', 'cancelled')->exists()
            || DB::table('accepted_lines')->where('quotation_id', $quotationId)->whereNull('released_at')->whereNull('booking_id')->exists();
    }
}
