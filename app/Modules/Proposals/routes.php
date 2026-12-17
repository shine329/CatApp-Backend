<?php

declare(strict_types=1);

use App\Modules\Proposals\Http\Admin\ProposalController;
use App\Modules\Proposals\Http\App\AppProposalController;
use Illuminate\Support\Facades\Route;

/*
 * Proposals and customer decisions (M2 spec § 4.5–4.7). Paths are under
 * /api/v1. Record visibility (the event's `canSeeEvent`, 404 "Proposal not
 * found.") is enforced in the actions; the middleware checks the permission
 * half.
 */

// ---------------------------------------------------------------- staff
Route::prefix('admin')->middleware('surface.admin')->group(function (): void {
    Route::get('proposals', [ProposalController::class, 'index'])
        ->middleware('permission:proposals.create,proposals.approve,proposals.publish,events.view.all');
    Route::get('events/{eventId}/proposal-options', [ProposalController::class, 'options']);
    Route::post('events/{eventId}/proposals', [ProposalController::class, 'store'])->middleware(['permission:proposals.create', 'idempotent']);

    Route::prefix('proposals/{id}')->group(function (): void {
        Route::get('/', [ProposalController::class, 'show']);
        Route::put('draft', [ProposalController::class, 'saveDraft'])->middleware('permission:proposals.create');
        Route::put('internal-notes', [ProposalController::class, 'internalNotes'])->middleware('permission:proposals.create');
        Route::post('submit-for-approval', [ProposalController::class, 'submit'])->middleware(['permission:proposals.create', 'idempotent']);
        Route::post('approval', [ProposalController::class, 'approval'])->middleware('permission:proposals.approve');
        Route::post('publish', [ProposalController::class, 'publish'])->middleware(['permission:proposals.publish', 'idempotent:required']);
        Route::post('withdraw', [ProposalController::class, 'withdraw'])->middleware('permission:proposals.publish');
        Route::post('revise', [ProposalController::class, 'revise'])->middleware(['permission:proposals.create', 'idempotent']);
        Route::get('customer-view', [ProposalController::class, 'customerView']);
        Route::post('decisions', [ProposalController::class, 'decision'])->middleware(['permission:proposals.publish,bookings.confirm', 'idempotent:required']);
    });
});

// ---------------------------------------------------------------- customer app
Route::prefix('app')->middleware('surface.app')->group(function (): void {
    Route::get('events/{id}/proposals', [AppProposalController::class, 'index']);
    Route::get('proposals/{id}', [AppProposalController::class, 'show']);
    Route::post('proposals/{id}/decision', [AppProposalController::class, 'decide'])->middleware('idempotent:required');
});
