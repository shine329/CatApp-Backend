<?php

declare(strict_types=1);

use App\Modules\Bookings\Actions\BackfillBookings;
use Illuminate\Database\Migrations\Migration;

/**
 * M2 → M3 data step (spec § 3): every unreleased accepted line without a
 * booking gets one (same rules as a live acceptance, `created_at` = the
 * line's) and its open `confirm-booking:{lineId}` task is re-keyed to the
 * booking. Idempotent: lines with `booking_id` and released lines are
 * skipped, so a re-run does nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(BackfillBookings::class)->run();
    }

    public function down(): void
    {
        // Data step: the bookings table itself is dropped by its own migration.
    }
};
