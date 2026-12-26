<?php

use App\Http\Controllers\Api\V1\Admin\PackAdminController;
use App\Http\Controllers\Api\V1\Admin\TenantAdminController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\Llm\LlmAdminController;
use App\Http\Controllers\Api\V1\Llm\LlmChatController;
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

    Route::post('/admin/tenants', [TenantAdminController::class, 'store'])->middleware('tenant')->name('api.admin.tenants.store');
    Route::put('/admin/tenants/{id}/pack-params', [TenantAdminController::class, 'packParams'])->middleware('tenant')->name('api.admin.tenants.pack-params');
    Route::post('/admin/tenants/{id}/activate', [TenantAdminController::class, 'activate'])->middleware('tenant')->name('api.admin.tenants.activate');
    Route::get('/admin/tenants/{id}/bootstrap-report', [TenantAdminController::class, 'bootstrapReport'])->middleware('tenant')->name('api.admin.tenants.bootstrap-report');

    Route::get('/admin/packs', [PackAdminController::class, 'index'])->middleware('tenant')->name('api.admin.packs.index');
    Route::get('/admin/packs/{packId}', [PackAdminController::class, 'show'])->middleware('tenant')->name('api.admin.packs.show');
    Route::post('/admin/tenants/{id}/pack-preview', [PackAdminController::class, 'preview'])->middleware('tenant')->name('api.admin.tenants.pack-preview');
    Route::post('/admin/tenants/{id}/pack-install', [PackAdminController::class, 'install'])->middleware('tenant')->name('api.admin.tenants.pack-install');
    Route::get('/admin/pack-operations/{opId}', [PackAdminController::class, 'operation'])->middleware('tenant')->name('api.admin.pack-operations.show');
    Route::get('/admin/pack-operations/{opId}/health', [PackAdminController::class, 'health'])->middleware('tenant')->name('api.admin.pack-operations.health');
});
