<?php

declare(strict_types=1);

namespace App\Modules\Bookings;

use Illuminate\Support\ServiceProvider;

/**
 * Bookings module wiring (M3): bookings, their history, customer change
 * requests and reviews. No schedules: partner reminders and automatic
 * completion are out of scope (spec § 1, decision U6).
 */
final class BookingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        //
    }
}
