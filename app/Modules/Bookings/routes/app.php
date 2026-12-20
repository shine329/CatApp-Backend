<?php

declare(strict_types=1);

use App\Modules\Bookings\Http\App\AppBookingController;
use Illuminate\Support\Facades\Route;

// ---------------------------------------------------------------- customer app (WP-C)
Route::prefix('app')->middleware('surface.app')->group(function (): void {
    Route::get('events/{id}/bookings', [AppBookingController::class, 'index']);
    Route::get('bookings/{id}', [AppBookingController::class, 'show']);
    Route::post('bookings/{id}/change-requests', [AppBookingController::class, 'changeRequest'])->middleware('idempotent');
    Route::get('bookings/{id}/review', [AppBookingController::class, 'review']);
    Route::put('bookings/{id}/review', [AppBookingController::class, 'saveReview'])->middleware('idempotent');
});
