<?php

declare(strict_types=1);

use App\Modules\Comms\Http\Admin\ConversationController;
use App\Modules\Comms\Http\Admin\MessageTemplateController;
use App\Modules\Comms\Http\App\AppConversationController;
use App\Modules\Comms\Http\Partner\PartnerConversationController;
use Illuminate\Support\Facades\Route;

/*
 * Conversations (M4a). Sending is made safe to retry by the body's
 * `clientId`, so these routes do not need `Idempotency-Key`.
 */
Route::prefix('app')->middleware('surface.app')->group(function (): void {
    Route::get('conversations', [AppConversationController::class, 'index']);
    Route::post('conversations', [AppConversationController::class, 'general']);
    Route::get('conversations/{id}', [AppConversationController::class, 'show']);
    Route::get('conversations/{id}/messages', [AppConversationController::class, 'messages']);
    Route::post('conversations/{id}/messages', [AppConversationController::class, 'send']);
    Route::post('conversations/{id}/read', [AppConversationController::class, 'read']);
    Route::get('events/{id}/conversation', [AppConversationController::class, 'forEvent']);
});

Route::prefix('admin')->middleware(['surface.admin', 'permission:comms.view'])->group(function (): void {
    Route::get('conversations', [ConversationController::class, 'index']);
    Route::post('conversations', [ConversationController::class, 'store']);
    Route::get('conversations/unread-count', [ConversationController::class, 'unreadCount']);
    Route::get('conversations/{id}', [ConversationController::class, 'show']);
    Route::post('conversations/{id}/messages', [ConversationController::class, 'send']);
    Route::post('conversations/{id}/read', [ConversationController::class, 'read']);
    Route::post('conversations/{id}/assign', [ConversationController::class, 'assign']);
    Route::post('conversations/{id}/status', [ConversationController::class, 'status']);
    Route::get('message-templates', [MessageTemplateController::class, 'index']);
    Route::post('message-templates', [MessageTemplateController::class, 'store'])->middleware('idempotent');
    Route::put('message-templates/{id}', [MessageTemplateController::class, 'update']);
});

Route::prefix('partner')->middleware('surface.partner')->group(function (): void {
    Route::get('conversations', [PartnerConversationController::class, 'index']);
    Route::post('conversations', [PartnerConversationController::class, 'store']);
    Route::get('conversations/unread-count', [PartnerConversationController::class, 'unreadCount']);
    Route::get('conversations/{id}', [PartnerConversationController::class, 'show']);
    Route::post('conversations/{id}/messages', [PartnerConversationController::class, 'send']);
    Route::post('conversations/{id}/read', [PartnerConversationController::class, 'read']);
});
