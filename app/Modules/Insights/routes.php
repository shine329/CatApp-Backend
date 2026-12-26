<?php

declare(strict_types=1);

use App\Modules\Insights\Http\Admin\InsightsController;
use App\Modules\Insights\Queries\Reports;
use Illuminate\Support\Facades\Route;

/*
 * Insights (M5): staff dashboard and reports, read-only. Every figure is
 * limited to the events the caller can see (`EventVisibility`).
 */
Route::prefix('admin')->middleware('surface.admin')->group(function (): void {
    Route::get('dashboard', [InsightsController::class, 'dashboard'])->middleware('permission:dashboard.view');
    Route::get('reports/{kind}', [InsightsController::class, 'report'])
        ->whereIn('kind', Reports::KINDS)
        ->middleware('permission:reports.view');
});
