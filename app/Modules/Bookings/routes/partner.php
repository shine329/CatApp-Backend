<?php

declare(strict_types=1);

use App\Modules\Bookings\Http\Partner\PartnerBookingController;
use Illuminate\Support\Facades\Route;

// ---------------------------------------------------------------- partner workspace (WP-B, spec § 4.2)
Route::prefix('partner')->middleware('surface.partner')->group(function (): void {
    Route::get('bookings', [PartnerBookingController::class, 'index']);
    Route::get('bookings/{id}', [PartnerBookingController::class, 'show']);
    Route::post('bookings/{id}/confirm', [PartnerBookingController::class, 'confirm'])->middleware('idempotent');
    Route::post('bookings/{id}/progress', [PartnerBookingController::class, 'progress'])->middleware('idempotent');
    Route::post('bookings/{id}/schedule-change', [PartnerBookingController::class, 'scheduleChange'])->middleware('idempotent');
});
