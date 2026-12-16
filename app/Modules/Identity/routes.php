<?php

declare(strict_types=1);

use App\Modules\Identity\Http\Admin\RoleController;
use App\Modules\Identity\Http\Admin\StaffController;
use App\Modules\Identity\Http\Admin\UserController;
use App\Modules\Identity\Http\Public\InvitationController;
use App\Modules\Identity\Http\Public\PasswordController;
use Illuminate\Support\Facades\Route;

/*
 * Identity routes added in M1 (staff user management, spec § 7). The M0
 * routes stay in routes/api.php. Paths are under /api/v1.
 */

// ---------------------------------------------------------------- public (signed out)
Route::prefix('public/auth')->middleware('surface.public')->group(function (): void {
    Route::post('password/forgot', [PasswordController::class, 'forgot'])->middleware('throttle:password-forgot');
    Route::post('password/reset', [PasswordController::class, 'reset'])->middleware('throttle:password-reset');
    Route::get('invitations/{token}', [InvitationController::class, 'show'])->middleware('throttle:invitations');
    Route::post('invitations/{token}/accept', [InvitationController::class, 'accept'])->middleware('throttle:invitations');
});

// ---------------------------------------------------------------- staff
Route::prefix('admin')->middleware('surface.admin')->group(function (): void {
    Route::get('staff', [StaffController::class, 'index']);

    Route::middleware('permission:users.manage')->group(function (): void {
        Route::get('users', [UserController::class, 'index']);
        Route::post('users', [UserController::class, 'store'])->middleware('idempotent');
        Route::post('users/invitations', [UserController::class, 'invite'])->middleware('idempotent');
        Route::patch('users/{id}', [UserController::class, 'update']);
        Route::delete('users/{id}', [UserController::class, 'destroy']);
        Route::post('users/{id}/status', [UserController::class, 'status']);
        Route::post('users/{id}/password-reset', [UserController::class, 'passwordReset']);
        Route::post('users/{id}/mfa-reset', [UserController::class, 'mfaReset']);
        Route::post('users/{id}/invitations', [UserController::class, 'resendInvitation']);
        Route::put('roles/{key}', [RoleController::class, 'update']);
    });
});
