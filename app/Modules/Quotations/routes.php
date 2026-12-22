<?php

declare(strict_types=1);

use App\Modules\Quotations\Http\Admin\CommissionRuleController;
use App\Modules\Quotations\Http\Admin\QuotationController;
use App\Modules\Quotations\Http\App\AppQuotationController;
use App\Modules\Quotations\Http\Partner\PartnerQuotationController;
use Illuminate\Support\Facades\Route;

/*
 * Quotations (M2 spec § 4.3, § 4.4). Paths are under /api/v1. Record
 * visibility (event access, partner scoping) is enforced in the actions with
 * 404s; the middleware checks the permission half. Partner availability
 * routes live in the Sourcing module.
 */

// ---------------------------------------------------------------- partner workspace
Route::prefix('partner')->middleware('surface.partner')->group(function (): void {
    Route::get('overview', [PartnerQuotationController::class, 'overview']);
    Route::get('requests', [PartnerQuotationController::class, 'requests']);
    Route::get('requests/{id}', [PartnerQuotationController::class, 'request']);
    Route::post('requests/{id}/respond', [PartnerQuotationController::class, 'respond']);
    Route::post('requests/{id}/quotations', [PartnerQuotationController::class, 'createDraft'])->middleware('idempotent');
    Route::get('quotations', [PartnerQuotationController::class, 'quotations']);
    Route::get('quotations/{id}', [PartnerQuotationController::class, 'quotation']);
    Route::put('quotations/{id}/draft', [PartnerQuotationController::class, 'saveDraft']);
    Route::post('quotations/{id}/submit', [PartnerQuotationController::class, 'submit'])->middleware('idempotent:required');
    Route::post('quotations/{id}/duplicate', [PartnerQuotationController::class, 'duplicate'])->middleware('idempotent');
    Route::post('quotations/{id}/withdraw', [PartnerQuotationController::class, 'withdraw']);
});

// ---------------------------------------------------------------- customer app (M3b § A3)
Route::prefix('app')->middleware('surface.app')->group(function (): void {
    Route::get('service-requests/{id}/quotations', [AppQuotationController::class, 'index']);
    Route::get('quotations/{id}', [AppQuotationController::class, 'show']);
    Route::post('quotations/{id}/accept', [AppQuotationController::class, 'accept'])->middleware('idempotent:required');
});

// ---------------------------------------------------------------- staff
Route::prefix('admin')->middleware('surface.admin')->group(function (): void {
    Route::prefix('quotations')->group(function (): void {
        Route::get('/', [QuotationController::class, 'index'])->middleware('permission:quotations.review,events.view.all,events.view.assigned');
        Route::get('{id}', [QuotationController::class, 'show']);
        Route::post('{id}/review', [QuotationController::class, 'review'])->middleware('permission:quotations.review');
        Route::post('{id}/request-revision', [QuotationController::class, 'requestRevision'])->middleware('permission:quotations.review');
        Route::post('{id}/approve', [QuotationController::class, 'approve'])->middleware('permission:quotations.approve');
        Route::post('{id}/reject', [QuotationController::class, 'reject'])->middleware('permission:quotations.review');
        Route::post('{id}/negotiation-notes', [QuotationController::class, 'negotiationNote'])->middleware('permission:quotations.review');
        Route::post('{id}/negotiated-versions', [QuotationController::class, 'negotiatedVersion'])->middleware(['permission:quotations.review', 'idempotent']);
        Route::post('{id}/pricing', [QuotationController::class, 'pricing'])->middleware('permission:quotations.review');
        Route::post('{id}/customer-visibility', [QuotationController::class, 'customerVisibility'])->middleware('permission:quotations.review,quotations.approve');
        Route::post('{id}/pricing/{pricingId}/decision', [QuotationController::class, 'decideOverride'])->middleware('permission:pricing.override');
    });

    Route::get('service-requests/{id}/comparison', [QuotationController::class, 'comparison'])->middleware('permission:quotations.review');

    Route::get('commission-rules', [CommissionRuleController::class, 'index'])->middleware('permission:internal.finance.view,commissions.manage');
    Route::post('commission-rules', [CommissionRuleController::class, 'store'])->middleware(['permission:commissions.manage', 'idempotent']);
    Route::put('commission-rules/{id}', [CommissionRuleController::class, 'update'])->middleware('permission:commissions.manage');
});
