<?php

declare(strict_types=1);

use App\Modules\Partners\Http\Admin\PartnerController as AdminPartnerController;
use App\Modules\Partners\Http\App\PartnerController as AppPartnerController;
use App\Modules\Partners\Http\Partner\ProfileController;
use App\Modules\Partners\Http\Public\PartnerApplicationController;
use Illuminate\Support\Facades\Route;

/*
 * Partners (M1 spec § 5). Paths are under /api/v1. Availability endpoints
 * (`/admin/partners/{id}/availability`, `/partner/availability`) land in M2.
 */

// ---------------------------------------------------------------- public
Route::prefix('public')->middleware('surface.public')->group(function (): void {
    Route::post('partner-applications', [PartnerApplicationController::class, 'store'])
        ->middleware(['throttle:partner-applications', 'idempotent']);
});

// ---------------------------------------------------------------- customer app
Route::prefix('app')->middleware('surface.app')->group(function (): void {
    Route::get('partners', [AppPartnerController::class, 'index']);
    Route::get('partners/{id}', [AppPartnerController::class, 'show']);
});

// ---------------------------------------------------------------- staff
Route::prefix('admin/partners')->middleware('surface.admin')->group(function (): void {
    Route::middleware('permission:partners.view')->group(function (): void {
        Route::get('/', [AdminPartnerController::class, 'index']);
        Route::get('{id}', [AdminPartnerController::class, 'show']);
        Route::post('{id}/notes', [AdminPartnerController::class, 'addNote']);
    });
    Route::middleware('permission:partners.manage')->group(function (): void {
        Route::post('/', [AdminPartnerController::class, 'store'])->middleware('idempotent');
        Route::patch('{id}', [AdminPartnerController::class, 'update']);
        Route::get('{id}/login', [AdminPartnerController::class, 'login']);
        Route::put('{id}/login', [AdminPartnerController::class, 'setLogin']);
        Route::post('{id}/documents', [AdminPartnerController::class, 'addDocument'])->middleware('idempotent');
    });
    Route::middleware('permission:partners.verify')->group(function (): void {
        Route::post('{id}/verification', [AdminPartnerController::class, 'verification']);
        Route::post('{id}/documents/{documentId}/review', [AdminPartnerController::class, 'reviewDocument']);
    });
});

// ---------------------------------------------------------------- partner workspace
Route::prefix('partner')->middleware('surface.partner')->group(function (): void {
    Route::get('profile', [ProfileController::class, 'show']);
    Route::patch('profile', [ProfileController::class, 'update']);
    Route::post('portfolio', [ProfileController::class, 'addPortfolio']);
    Route::delete('portfolio/{id}', [ProfileController::class, 'removePortfolio']);
    Route::post('documents', [ProfileController::class, 'addDocument'])->middleware('idempotent');
});
