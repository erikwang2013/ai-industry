<?php

use App\Http\Controllers\Api\V1\Admin\ConfigAdminController;
use App\Http\Controllers\Api\V1\Admin\DictionaryAdminController;
use App\Http\Controllers\Api\V1\Admin\PartnerAdminController;
use App\Http\Controllers\Api\V1\Admin\WorkCalendarAdminController;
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

    Route::get('/admin/configs', [ConfigAdminController::class, 'index'])->middleware('tenant')->name('api.admin.configs.index');
    Route::get('/admin/configs/{key}', [ConfigAdminController::class, 'show'])->middleware('tenant')->name('api.admin.configs.show');
    Route::put('/admin/configs/{key}', [ConfigAdminController::class, 'update'])->middleware('tenant')->name('api.admin.configs.update');

    Route::get('/admin/dictionaries/{dict_code}/items', [DictionaryAdminController::class, 'index'])->middleware('tenant')->name('api.admin.dictionaries.items.index');
    Route::post('/admin/dictionaries/{dict_code}/items', [DictionaryAdminController::class, 'store'])->middleware('tenant')->name('api.admin.dictionaries.items.store');
    Route::match(['patch', 'put'], '/admin/dictionaries/{dict_code}/items/{item_code}', [DictionaryAdminController::class, 'update'])->middleware('tenant')->name('api.admin.dictionaries.items.update');
    Route::delete('/admin/dictionaries/{dict_code}/items/{item_code}', [DictionaryAdminController::class, 'destroy'])->middleware('tenant')->name('api.admin.dictionaries.items.destroy');

    Route::get('/admin/partners', [PartnerAdminController::class, 'index'])->middleware('tenant')->name('api.admin.partners.index');
    Route::post('/admin/partners', [PartnerAdminController::class, 'store'])->middleware('tenant')->name('api.admin.partners.store');
    Route::get('/admin/partners/{id}', [PartnerAdminController::class, 'show'])->middleware('tenant')->whereNumber('id')->name('api.admin.partners.show');
    Route::match(['patch', 'put'], '/admin/partners/{id}', [PartnerAdminController::class, 'update'])->middleware('tenant')->whereNumber('id')->name('api.admin.partners.update');
    Route::delete('/admin/partners/{id}', [PartnerAdminController::class, 'destroy'])->middleware('tenant')->whereNumber('id')->name('api.admin.partners.destroy');

    Route::get('/admin/work-calendar', [WorkCalendarAdminController::class, 'index'])->middleware('tenant')->name('api.admin.work-calendar.index');
    Route::post('/admin/work-calendar', [WorkCalendarAdminController::class, 'store'])->middleware('tenant')->name('api.admin.work-calendar.store');
    Route::delete('/admin/work-calendar/{id}', [WorkCalendarAdminController::class, 'destroy'])->middleware('tenant')->whereNumber('id')->name('api.admin.work-calendar.destroy');
});
