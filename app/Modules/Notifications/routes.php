<?php

declare(strict_types=1);

use App\Modules\Notifications\Http\App\AppNotificationController;
use Illuminate\Support\Facades\Route;

Route::prefix('app')->middleware('surface.app')->group(function (): void {
    Route::get('notifications', [AppNotificationController::class, 'index']);
    Route::post('notifications/read-all', [AppNotificationController::class, 'readAll']);
    Route::post('notifications/{id}/read', [AppNotificationController::class, 'read']);
});
