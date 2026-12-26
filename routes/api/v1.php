<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\Llm\LlmAdminController;
use App\Http\Controllers\Api\V1\Llm\LlmChatController;
use App\Http\Controllers\Api\V1\Notification\AdminNotificationTemplateController;
use App\Http\Controllers\Api\V1\Notification\NotificationController;
use App\Http\Controllers\Api\V1\Notification\NotificationPreferenceController;
use Illuminate\Support\Facades\Route;

// API v1 routes; mounted under /api/v1 by routes/api.php.

Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware(['throttle:login', 'throttle:login-ip'])
    ->name('api.auth.login');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware('tenant')->name('api.auth.logout');
    Route::post('/auth/logout-all', [AuthController::class, 'logoutAll'])->middleware('tenant')->name('api.auth.logout-all');
    Route::get('/me', [AuthController::class, 'me'])->middleware('tenant')->name('api.me');
    Route::put('/me/password', [AuthController::class, 'changePassword'])->middleware('tenant')->name('api.me.password');

    Route::get('/admin/llm/providers', [LlmAdminController::class, 'providers'])->middleware('tenant')->name('api.admin.llm.providers');
    Route::get('/admin/llm/config', [LlmAdminController::class, 'config'])->middleware('tenant')->name('api.admin.llm.config');
    Route::put('/admin/llm/config', [LlmAdminController::class, 'updateConfig'])->middleware('tenant')->name('api.admin.llm.config.update');
    Route::post('/admin/llm/test', [LlmAdminController::class, 'test'])->middleware('tenant')->name('api.admin.llm.test');
    Route::post('/llm/chat', [LlmChatController::class, 'chat'])->middleware('tenant')->name('api.llm.chat');

    Route::get('/notifications', [NotificationController::class, 'index'])->middleware('tenant')->name('api.notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->middleware('tenant')->name('api.notifications.read-all');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->middleware('tenant')->whereNumber('id')->name('api.notifications.read');

    Route::get('/me/notification-preferences', [NotificationPreferenceController::class, 'index'])->middleware('tenant')->name('api.me.notification-preferences');
    Route::put('/me/notification-preferences', [NotificationPreferenceController::class, 'update'])->middleware('tenant')->name('api.me.notification-preferences.update');

    Route::get('/admin/notification-templates', [AdminNotificationTemplateController::class, 'index'])->middleware('tenant')->name('api.admin.notification-templates.index');
    Route::post('/admin/notification-templates', [AdminNotificationTemplateController::class, 'store'])->middleware('tenant')->name('api.admin.notification-templates.store');
    Route::put('/admin/notification-templates/{code}', [AdminNotificationTemplateController::class, 'update'])->middleware('tenant')->where('code', '[A-Za-z0-9][A-Za-z0-9_.-]{0,63}')->name('api.admin.notification-templates.update');
    Route::post('/admin/notification-templates/{code}/test', [AdminNotificationTemplateController::class, 'test'])->middleware('tenant')->where('code', '[A-Za-z0-9][A-Za-z0-9_.-]{0,63}')->name('api.admin.notification-templates.test');
});
