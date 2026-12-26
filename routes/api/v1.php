<?php

use App\Http\Controllers\Api\V1\Archive\ArchiveController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DataRequest\DataRequestController;
use App\Http\Controllers\Api\V1\Import\ImportController;
use App\Http\Controllers\Api\V1\Llm\LlmAdminController;
use App\Http\Controllers\Api\V1\Llm\LlmChatController;
use App\Http\Controllers\Api\V1\Retention\RetentionController;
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

    Route::get('/import/template', [ImportController::class, 'template'])->middleware('tenant')->name('api.import.template');
    Route::post('/import/preview', [ImportController::class, 'preview'])->middleware('tenant')->name('api.import.preview');
    Route::post('/import/commit', [ImportController::class, 'commit'])->middleware('tenant')->name('api.import.commit');

    Route::get('/data-requests', [DataRequestController::class, 'index'])->middleware('tenant')->name('api.data-requests.index');
    Route::post('/data-requests', [DataRequestController::class, 'store'])->middleware('tenant')->name('api.data-requests.store');
    Route::get('/data-requests/{id}', [DataRequestController::class, 'show'])->middleware('tenant')->name('api.data-requests.show');
    Route::post('/data-requests/{id}/process', [DataRequestController::class, 'process'])->middleware('tenant')->name('api.data-requests.process');

    Route::post('/admin/archives/export', [ArchiveController::class, 'export'])->middleware('tenant')->name('api.admin.archives.export');
    Route::get('/admin/retention/summary', [RetentionController::class, 'summary'])->middleware('tenant')->name('api.admin.retention.summary');
});
