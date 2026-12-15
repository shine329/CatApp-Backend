<?php

declare(strict_types=1);

use App\Modules\Catalog\Http\Admin\CatalogController;
use App\Modules\Catalog\Http\Admin\FormSchemaController;
use App\Modules\Catalog\Http\Public\PublicCatalogController;
use Illuminate\Support\Facades\Route;

/*
 * Catalogue (spec § 2). Paths are under /api/v1.
 */

Route::prefix('public/catalog')->middleware('surface.public')->group(function (): void {
    Route::get('event-categories', [PublicCatalogController::class, 'eventCategories']);
    Route::get('service-categories', [PublicCatalogController::class, 'serviceCategories']);
    Route::get('form-schemas', [PublicCatalogController::class, 'formSchemas']);
});

Route::prefix('admin/catalog')->middleware('surface.admin')->group(function (): void {
    Route::get('event-categories', [CatalogController::class, 'eventCategories']);
    Route::post('event-categories', [CatalogController::class, 'storeEventCategory'])
        ->middleware(['permission:catalog.manage,content.manage', 'idempotent']);
    Route::put('event-categories/{id}', [CatalogController::class, 'updateEventCategory'])
        ->middleware('permission:catalog.manage,content.manage')->where('id', '[a-z0-9][a-z0-9_]{0,63}');

    Route::get('service-categories', [CatalogController::class, 'serviceCategories']);
    Route::post('service-categories', [CatalogController::class, 'storeServiceCategory'])
        ->middleware(['permission:catalog.manage', 'idempotent']);
    Route::put('service-categories/{id}', [CatalogController::class, 'updateServiceCategory'])
        ->middleware('permission:catalog.manage')->where('id', '[a-z0-9][a-z0-9_]{0,63}');

    Route::get('forms/{key}/versions', [FormSchemaController::class, 'versions'])->where('key', '[a-z0-9][a-z0-9_]{0,63}');
    Route::get('forms/{key}', [FormSchemaController::class, 'show'])->where('key', '[a-z0-9][a-z0-9_]{0,63}');
    Route::put('forms/{key}/draft', [FormSchemaController::class, 'saveDraft'])
        ->middleware('permission:catalog.manage')->where('key', '[a-z0-9][a-z0-9_]{0,63}');
    Route::post('forms/{key}/publish', [FormSchemaController::class, 'publish'])
        ->middleware(['permission:catalog.manage', 'idempotent'])->where('key', '[a-z0-9][a-z0-9_]{0,63}');
});
