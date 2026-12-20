<?php

declare(strict_types=1);

use App\Modules\Sourcing\Http\Admin\AvailabilityController as AdminAvailabilityController;
use App\Modules\Sourcing\Http\Admin\InvitationController;
use App\Modules\Sourcing\Http\App\InvitationController as AppInvitationController;
use App\Modules\Sourcing\Http\Partner\AvailabilityController as PartnerAvailabilityController;
use Illuminate\Support\Facades\Route;

/*
 * Sourcing (M2 spec § 4.2 and the `/partner/availability` routes of § 4.3).
 * Paths are under /api/v1. Record access (event visibility) is enforced in
 * the actions with 404s; the middleware checks the permission half.
 */

// ---------------------------------------------------------------- staff
Route::prefix('admin')->middleware('surface.admin')->group(function (): void {
    Route::middleware('permission:quotations.request')->group(function (): void {
        Route::get('service-requests/{id}/eligible-partners', [InvitationController::class, 'eligible']);
        Route::post('service-requests/{id}/invitations', [InvitationController::class, 'send'])->middleware('idempotent:required');
        Route::post('invitations/{id}/withdraw', [InvitationController::class, 'withdraw']);
        Route::post('invitations/{id}/follow-up', [InvitationController::class, 'followUp']);
        Route::post('invitations/{id}/answer', [InvitationController::class, 'answer']);
    });

    Route::get('quotation-requests/overdue', [InvitationController::class, 'overdue'])
        ->middleware('permission:quotations.request,quotations.review,events.view.all,events.view.assigned');

    Route::get('partners/{id}/availability', [AdminAvailabilityController::class, 'show'])
        ->middleware('permission:partners.view,events.view.all,events.view.assigned');
});

// ---------------------------------------------------------------- partner workspace
Route::prefix('partner')->middleware('surface.partner')->group(function (): void {
    Route::get('availability', [PartnerAvailabilityController::class, 'show']);
    Route::put('availability/{date}', [PartnerAvailabilityController::class, 'update']);
});

// ---------------------------------------------------------------- customer app
Route::prefix('app')->middleware('surface.app')->group(function (): void {
    Route::post('service-requests/{id}/invitations', [AppInvitationController::class, 'send'])->middleware('idempotent:required');
});
