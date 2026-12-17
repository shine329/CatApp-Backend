<?php

declare(strict_types=1);

use App\Modules\Content\Http\Admin\ContentController;
use App\Modules\Content\Http\Public\PublicConfigController;
use App\Modules\Content\Http\Public\PublicContentController;
use App\Modules\Content\Http\Public\PublicFileController;
use Illuminate\Support\Facades\Route;

/*
 * Content (spec § 3) and public images (§ 3.4, decision 6). Paths are under /api/v1.
 */

Route::prefix('public')->middleware('surface.public')->group(function (): void {
    Route::get('content/home', [PublicContentController::class, 'home']);
    Route::get('content/inspiration', [PublicContentController::class, 'inspiration']);
    Route::get('support/faqs', [PublicContentController::class, 'faqs']);
    Route::get('config', [PublicConfigController::class, 'show']);
});

// Images load many at a time (a home screen, a gallery), so they get their
// own per-IP budget instead of the 60/min public one. The `surface.public`
// group holds nothing else.
Route::get('public/files/{id}', [PublicFileController::class, 'show'])
    ->middleware('throttle:600,1')
    ->where('id', '[0-9A-Za-z]{26}');

Route::prefix('admin/content')->middleware('surface.admin')->group(function (): void {
    Route::get('inspiration', [ContentController::class, 'inspiration']);
    Route::post('inspiration', [ContentController::class, 'storeInspiration'])->middleware(['permission:content.manage', 'idempotent']);
    Route::put('inspiration/{id}', [ContentController::class, 'updateInspiration'])->middleware('permission:content.manage')->whereUlid('id');
    Route::delete('inspiration/{id}', [ContentController::class, 'destroyInspiration'])->middleware('permission:content.manage')->whereUlid('id');

    Route::get('home', [ContentController::class, 'home']);
    Route::post('home', [ContentController::class, 'storeHome'])->middleware(['permission:content.manage', 'idempotent']);
    Route::put('home/{id}', [ContentController::class, 'updateHome'])->middleware('permission:content.manage')->whereUlid('id');

    Route::get('faqs', [ContentController::class, 'faqs']);
    Route::post('faqs', [ContentController::class, 'storeFaq'])->middleware(['permission:content.manage', 'idempotent']);
    Route::put('faqs/{id}', [ContentController::class, 'updateFaq'])->middleware('permission:content.manage')->whereUlid('id');
    Route::delete('faqs/{id}', [ContentController::class, 'destroyFaq'])->middleware('permission:content.manage')->whereUlid('id');
});
