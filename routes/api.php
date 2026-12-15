<?php

declare(strict_types=1);

use App\Modules\Files\Http\FileController;
use App\Modules\Identity\Http\Admin\AccessController;
use App\Modules\Identity\Http\App\CustomerAuthController;
use App\Modules\Identity\Http\Console\AuthController;
use Illuminate\Support\Facades\Route;

/*
 * All routes here are under /api/v1 (bootstrap/app.php). Surfaces, design § 5.1:
 *
 *   /public   no auth, throttled per IP
 *   /app      customers, Bearer token, guard `customer`
 *   /admin    staff, session cookie + X-XSRF-TOKEN, guard `staff`
 *   /partner  partner users, session cookie + X-XSRF-TOKEN, guard `partner`
 *   /auth     console sign-in (staff and partner), session cookie
 *
 * Console routes run the `web` group (cookies, session, CSRF); /app and
 * /public never start a session.
 */

// ---------------------------------------------------------------- public
Route::prefix('public')->middleware('throttle:public')->group(function (): void {
    Route::post('auth/otp', [CustomerAuthController::class, 'requestOtp']);
    Route::post('auth/otp/verify', [CustomerAuthController::class, 'verifyOtp']);

    Route::post('uploads', [FileController::class, 'store'])
        ->middleware(['throttle:public-uploads', 'idempotent'])
        ->defaults('surface', 'public');
});

// ---------------------------------------------------------------- customer app
Route::prefix('app')->middleware(['auth:customer', 'customer.token', 'throttle:api'])->group(function (): void {
    Route::post('auth/logout', [CustomerAuthController::class, 'logout']);
    Route::post('devices', [CustomerAuthController::class, 'registerDevice'])->middleware('idempotent');

    Route::post('uploads', [FileController::class, 'store'])->middleware(['throttle:uploads', 'idempotent'])->defaults('surface', 'app');
    Route::get('files/{id}', [FileController::class, 'show'])->defaults('surface', 'app');
});

// ---------------------------------------------------------------- console sign-in
Route::prefix('auth')->middleware('web')->group(function (): void {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:console-login');
    Route::post('mfa/verify', [AuthController::class, 'verifyMfa'])->middleware('throttle:console-mfa');

    Route::middleware(['auth:staff,partner', 'console.active', 'throttle:api'])->group(function (): void {
        Route::get('me', [AuthController::class, 'me']);
        Route::patch('me', [AuthController::class, 'updateMe']);
        Route::post('logout', [AuthController::class, 'logout']);
    });
});

// ---------------------------------------------------------------- staff
Route::prefix('admin')->middleware(['web', 'auth:staff', 'console.active:internal', 'throttle:api'])->group(function (): void {
    Route::get('permissions', [AccessController::class, 'permissions']);
    Route::get('roles', [AccessController::class, 'roles']); // any staff user (spec § 7.2)

    Route::post('uploads', [FileController::class, 'store'])->middleware(['throttle:uploads', 'idempotent'])->defaults('surface', 'admin');
    Route::get('files/{id}', [FileController::class, 'show'])->defaults('surface', 'admin');
});

// ---------------------------------------------------------------- partner workspace
Route::prefix('partner')->middleware(['web', 'auth:partner', 'console.active:partner', 'permission:partner.portal', 'throttle:api'])->group(function (): void {
    Route::post('uploads', [FileController::class, 'store'])->middleware(['throttle:uploads', 'idempotent'])->defaults('surface', 'partner');
    Route::get('files/{id}', [FileController::class, 'show'])->defaults('surface', 'partner');
});

// ---------------------------------------------------------------- module routes
// Each module may add `app/Modules/<Name>/routes.php`, using the surface
// middleware groups `surface.public|app|admin|partner` (bootstrap/app.php).
foreach (glob(app_path('Modules/*/routes.php')) ?: [] as $moduleRoutes) {
    require $moduleRoutes;
}
