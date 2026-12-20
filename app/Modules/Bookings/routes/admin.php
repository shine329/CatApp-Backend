<?php

declare(strict_types=1);

use App\Modules\Bookings\Http\Admin\BookingActionController;
use App\Modules\Bookings\Http\Admin\BookingController;
use App\Modules\Bookings\Http\Admin\ChangeRequestController;
use Illuminate\Support\Facades\Route;

// ---------------------------------------------------------------- staff
Route::prefix('admin')->middleware('surface.admin')->group(function (): void {
    Route::get('bookings', [BookingController::class, 'index'])->middleware('permission:bookings.view,events.view.assigned');
    Route::get('bookings/{id}', [BookingController::class, 'show'])->middleware('permission:bookings.view,events.view.assigned');

    // Actions (M3 spec § 4.1). Routes marked "exec" also admit the booking's
    // assigned executive; the action checks that half (403 otherwise).
    Route::prefix('bookings/{id}')->group(function (): void {
        $staff = 'permission:bookings.view,events.view.assigned,bookings.confirm,bookings.manage';
        Route::post('request-partner-confirmation', [BookingActionController::class, 'requestPartnerConfirmation'])->middleware([$staff, 'idempotent']); // exec
        Route::post('partner-answer', [BookingActionController::class, 'partnerAnswer'])->middleware([$staff, 'idempotent']); // exec
        Route::post('confirm', [BookingActionController::class, 'confirm'])->middleware(['permission:bookings.confirm', 'idempotent']);
        Route::post('status', [BookingActionController::class, 'status'])->middleware([$staff, 'idempotent']); // exec → completed
        Route::post('reschedule', [BookingActionController::class, 'reschedule'])->middleware(['permission:bookings.manage', 'idempotent']);
        Route::post('replace-partner', [BookingActionController::class, 'replacePartner'])->middleware(['permission:bookings.manage', 'idempotent']);
        Route::post('scope', [BookingActionController::class, 'scope'])->middleware(['permission:bookings.manage', 'idempotent']);
        Route::post('cancellation-request', [BookingActionController::class, 'cancellationRequest'])->middleware([$staff, 'idempotent']); // exec
        Route::post('cancellation-decision', [BookingActionController::class, 'cancellationDecision'])->middleware(['permission:bookings.manage', 'idempotent']);
        Route::post('review', [BookingActionController::class, 'review'])->middleware([$staff, 'idempotent']); // exec
    });

    // Customer change requests (M3 spec § 4.3).
    Route::get('booking-change-requests', [ChangeRequestController::class, 'index'])->middleware('permission:bookings.view');
    Route::post('booking-change-requests/{id}/start-review', [ChangeRequestController::class, 'startReview'])->middleware(['permission:bookings.manage', 'idempotent']);
    Route::post('booking-change-requests/{id}/decision', [ChangeRequestController::class, 'decision'])->middleware(['permission:bookings.manage', 'idempotent']);
});
