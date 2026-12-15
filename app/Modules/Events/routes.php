<?php

declare(strict_types=1);

use App\Modules\Events\Http\Admin\EventController as AdminEventController;
use App\Modules\Events\Http\Admin\SavedFilterController;
use App\Modules\Events\Http\Admin\ServiceRequestController;
use App\Modules\Events\Http\App\EventController as AppEventController;
use Illuminate\Support\Facades\Route;

/*
 * Events and service requests (M1 spec § 6.5, § 6.6). Paths are under
 * /api/v1. "access" rules (record visibility) are enforced in the actions
 * (404 "Event not found."); the middleware checks the permission half.
 * Static segments (`export`, `assign`) are registered before `{id}`.
 */

// ---------------------------------------------------------------- staff
Route::prefix('admin')->middleware('surface.admin')->group(function (): void {
    Route::prefix('events')->group(function (): void {
        Route::get('/', [AdminEventController::class, 'index'])->middleware('permission:events.view.all,events.view.assigned');
        Route::get('export', [AdminEventController::class, 'export'])->middleware('permission:events.export');
        Route::post('/', [AdminEventController::class, 'store'])->middleware(['permission:events.create', 'idempotent']);
        Route::post('assign', [AdminEventController::class, 'assign'])->middleware('permission:events.assign');

        Route::get('{id}', [AdminEventController::class, 'show']);
        Route::patch('{id}', [AdminEventController::class, 'update'])->middleware('permission:events.edit');
        Route::post('{id}/submit', [AdminEventController::class, 'submit'])->middleware(['permission:events.create', 'idempotent']);
        Route::post('{id}/verify-requirements', [AdminEventController::class, 'verify'])->middleware('permission:events.edit');
        Route::post('{id}/clarification', [AdminEventController::class, 'clarification'])->middleware('permission:events.edit');
        Route::post('{id}/notes', [AdminEventController::class, 'note']);
        Route::post('{id}/attachments', [AdminEventController::class, 'attachment'])->middleware('permission:events.edit');
        Route::post('{id}/escalate', [AdminEventController::class, 'escalate']);
        Route::post('{id}/cancel', [AdminEventController::class, 'cancel'])->middleware('permission:events.cancel');
        Route::post('{id}/close', [AdminEventController::class, 'close'])->middleware('permission:bookings.manage,events.cancel');
        Route::post('{eventId}/services', [AdminEventController::class, 'addService'])->middleware(['permission:events.edit', 'idempotent']);
    });

    Route::prefix('service-requests')->group(function (): void {
        Route::get('/', [ServiceRequestController::class, 'index'])->middleware('permission:events.view.all,events.view.assigned');
        Route::put('{id}/requirements', [ServiceRequestController::class, 'requirements'])->middleware('permission:events.edit');
        Route::post('{id}/cancel', [ServiceRequestController::class, 'cancel'])->middleware('permission:events.cancel,events.edit');
    });

    Route::get('saved-filters', [SavedFilterController::class, 'index']);
    Route::post('saved-filters', [SavedFilterController::class, 'store'])->middleware('idempotent');
    Route::delete('saved-filters/{id}', [SavedFilterController::class, 'destroy']);
});

// ---------------------------------------------------------------- customer app
Route::prefix('app/events')->middleware('surface.app')->group(function (): void {
    Route::get('/', [AppEventController::class, 'index']);
    Route::post('/', [AppEventController::class, 'store'])->middleware('idempotent');
    Route::get('{id}', [AppEventController::class, 'show']);
    Route::match(['put', 'patch'], '{id}', [AppEventController::class, 'update']);
    Route::delete('{id}', [AppEventController::class, 'destroy']);
    Route::post('{id}/submit', [AppEventController::class, 'submit'])->middleware('idempotent:required');
    Route::get('{id}/service-requests', [AppEventController::class, 'serviceRequests']);
    Route::get('{id}/activity', [AppEventController::class, 'activity']);
    Route::post('{id}/attachments', [AppEventController::class, 'addAttachments']);
    Route::delete('{id}/attachments/{attachmentId}', [AppEventController::class, 'removeAttachment']);
    Route::post('{id}/alternative-dates', [AppEventController::class, 'alternativeDates']);
    Route::post('{id}/cancellation-request', [AppEventController::class, 'cancellationRequest']);
});
