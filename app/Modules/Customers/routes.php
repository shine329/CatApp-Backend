<?php

declare(strict_types=1);

use App\Modules\Customers\Http\Admin\CustomerController;
use App\Modules\Customers\Http\App\ProfileController;
use Illuminate\Support\Facades\Route;

// Paths are under /api/v1 (routes/api.php). M1 spec § 4.3, § 4.4.

Route::prefix('admin/customers')->middleware('surface.admin')->group(function (): void {
    Route::get('/', [CustomerController::class, 'index'])->middleware('permission:customers.view');
    Route::post('/', [CustomerController::class, 'store'])->middleware(['permission:customers.manage', 'idempotent']);
    Route::post('duplicates', [CustomerController::class, 'duplicates'])->middleware('permission:customers.view');
    Route::get('{id}', [CustomerController::class, 'show'])->middleware('permission:customers.view');
    Route::patch('{id}', [CustomerController::class, 'update'])->middleware('permission:customers.manage');
    Route::post('{id}/assign', [CustomerController::class, 'assign'])->middleware('permission:customers.manage');
    Route::post('{id}/notes', [CustomerController::class, 'addNote'])->middleware('permission:customers.view');
    Route::post('{targetId}/merge', [CustomerController::class, 'merge'])->middleware('permission:customers.merge');
});

Route::prefix('app')->middleware('surface.app')->group(function (): void {
    Route::get('me', [ProfileController::class, 'show']);
    Route::put('me', [ProfileController::class, 'update']);
});
