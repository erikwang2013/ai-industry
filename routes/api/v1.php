<?php

use App\Http\Controllers\Api\V1\Admin\ArchiveAdminController;
use App\Http\Controllers\Api\V1\Admin\AuditExportController;
use App\Http\Controllers\Api\V1\Admin\ConfigAdminController;
use App\Http\Controllers\Api\V1\Admin\DictionaryAdminController;
use App\Http\Controllers\Api\V1\Admin\FeatureFlagAdminController;
use App\Http\Controllers\Api\V1\Admin\OpsHealthAdminController;
use App\Http\Controllers\Api\V1\Admin\PackAdminController;
use App\Http\Controllers\Api\V1\Admin\PackOverrideAdminController;
use App\Http\Controllers\Api\V1\Admin\PackSwitchAdminController;
use App\Http\Controllers\Api\V1\Admin\PackUpgradeAdminController;
use App\Http\Controllers\Api\V1\Admin\PartnerAdminController;
use App\Http\Controllers\Api\V1\Admin\TenantAdminController;
use App\Http\Controllers\Api\V1\Admin\UserSecurityAdminController;
use App\Http\Controllers\Api\V1\Admin\WorkCalendarAdminController;
use App\Http\Controllers\Api\V1\Agent\AgentController;
use App\Http\Controllers\Api\V1\Agent\AgentRunController;
use App\Http\Controllers\Api\V1\Agent\QaController;
use App\Http\Controllers\Api\V1\Approval\ApprovalController;
use App\Http\Controllers\Api\V1\Archive\ArchiveController;
use App\Http\Controllers\Api\V1\Attachment\AttachmentController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DataRequest\DataRequestController;
use App\Http\Controllers\Api\V1\Entity\EntityController;
use App\Http\Controllers\Api\V1\Entity\EntityExportController;
use App\Http\Controllers\Api\V1\Form\FormController;
use App\Http\Controllers\Api\V1\Import\ImportController;
use App\Http\Controllers\Api\V1\Llm\LlmAdminController;
use App\Http\Controllers\Api\V1\Llm\LlmChatController;
use App\Http\Controllers\Api\V1\Meta\LookupController;
use App\Http\Controllers\Api\V1\Meta\MetaController;
use App\Http\Controllers\Api\V1\Notification\AdminNotificationTemplateController;
use App\Http\Controllers\Api\V1\Notification\NotificationController;
use App\Http\Controllers\Api\V1\Notification\NotificationPreferenceController;
use App\Http\Controllers\Api\V1\Retention\RetentionController;
use App\Http\Controllers\Api\V1\SessionController;
use Illuminate\Support\Facades\Route;

// API v1 routes; mounted under /api/v1 by routes/api.php.

Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware(['throttle:login', 'throttle:login-ip'])
    ->name('api.auth.login');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware('tenant')->name('api.auth.logout');
    Route::post('/auth/logout-all', [AuthController::class, 'logoutAll'])->middleware('tenant')->name('api.auth.logout-all');
    Route::get('/me', [AuthController::class, 'me'])->middleware('tenant')->name('api.me');
    Route::patch('/me/locale', [AuthController::class, 'updateLocale'])->middleware('tenant')->name('api.me.locale');
    Route::put('/me/password', [AuthController::class, 'changePassword'])->middleware('tenant')->name('api.me.password');
    Route::get('/me/mfa', [AuthController::class, 'mfaStatus'])->middleware('tenant')->name('api.me.mfa');
    Route::post('/me/mfa/setup', [AuthController::class, 'mfaSetup'])->middleware(['tenant', 'throttle:mfa'])->name('api.me.mfa.setup');
    Route::post('/me/mfa/enable', [AuthController::class, 'mfaEnable'])->middleware(['tenant', 'throttle:mfa'])->name('api.me.mfa.enable');
    Route::post('/me/mfa/disable', [AuthController::class, 'mfaDisable'])->middleware(['tenant', 'throttle:mfa'])->name('api.me.mfa.disable');
    Route::get('/me/sessions', [SessionController::class, 'index'])->middleware('tenant')->name('api.me.sessions.index');
    Route::delete('/me/sessions/{id}', [SessionController::class, 'destroy'])->middleware('tenant')->whereNumber('id')->name('api.me.sessions.destroy');
    Route::post('/me/sessions/revoke-others', [SessionController::class, 'revokeOthers'])->middleware('tenant')->name('api.me.sessions.revoke-others');

    Route::get('/admin/llm/providers', [LlmAdminController::class, 'providers'])->middleware('tenant')->name('api.admin.llm.providers');
    Route::get('/admin/llm/config', [LlmAdminController::class, 'config'])->middleware('tenant')->name('api.admin.llm.config');
    Route::put('/admin/llm/config', [LlmAdminController::class, 'updateConfig'])->middleware('tenant')->name('api.admin.llm.config.update');
    Route::post('/admin/llm/test', [LlmAdminController::class, 'test'])->middleware(['tenant', 'feature:llm'])->name('api.admin.llm.test');
    Route::post('/llm/chat', [LlmChatController::class, 'chat'])->middleware(['tenant', 'feature:llm'])->name('api.llm.chat');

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

    Route::get('/import/template', [ImportController::class, 'template'])->middleware(['tenant', 'feature:import'])->name('api.import.template');
    Route::post('/import/preview', [ImportController::class, 'preview'])->middleware(['tenant', 'feature:import'])->name('api.import.preview');
    Route::post('/import/commit', [ImportController::class, 'commit'])->middleware(['tenant', 'feature:import'])->name('api.import.commit');

    Route::get('/data-requests', [DataRequestController::class, 'index'])->middleware(['tenant', 'feature:data_requests'])->name('api.data-requests.index');
    Route::post('/data-requests', [DataRequestController::class, 'store'])->middleware(['tenant', 'feature:data_requests'])->name('api.data-requests.store');
    Route::get('/data-requests/{id}', [DataRequestController::class, 'show'])->middleware(['tenant', 'feature:data_requests'])->name('api.data-requests.show');
    Route::post('/data-requests/{id}/process', [DataRequestController::class, 'process'])->middleware(['tenant', 'feature:data_requests'])->name('api.data-requests.process');

    Route::post('/admin/archives/export', [ArchiveController::class, 'export'])->middleware(['tenant', 'feature:archive_export'])->name('api.admin.archives.export');
    Route::get('/admin/retention/summary', [RetentionController::class, 'summary'])->middleware(['tenant', 'feature:retention'])->name('api.admin.retention.summary');

    Route::get('/notifications', [NotificationController::class, 'index'])->middleware('tenant')->name('api.notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->middleware('tenant')->name('api.notifications.read-all');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->middleware('tenant')->whereNumber('id')->name('api.notifications.read');

    Route::get('/me/notification-preferences', [NotificationPreferenceController::class, 'index'])->middleware('tenant')->name('api.me.notification-preferences');
    Route::put('/me/notification-preferences', [NotificationPreferenceController::class, 'update'])->middleware('tenant')->name('api.me.notification-preferences.update');

    Route::get('/admin/notification-templates', [AdminNotificationTemplateController::class, 'index'])->middleware('tenant')->name('api.admin.notification-templates.index');
    Route::post('/admin/notification-templates', [AdminNotificationTemplateController::class, 'store'])->middleware('tenant')->name('api.admin.notification-templates.store');
    Route::put('/admin/notification-templates/{code}', [AdminNotificationTemplateController::class, 'update'])->middleware('tenant')->where('code', '[A-Za-z0-9][A-Za-z0-9_.-]{0,63}')->name('api.admin.notification-templates.update');
    Route::post('/admin/notification-templates/{code}/test', [AdminNotificationTemplateController::class, 'test'])->middleware('tenant')->where('code', '[A-Za-z0-9][A-Za-z0-9_.-]{0,63}')->name('api.admin.notification-templates.test');

    Route::get('/dashboards', [DashboardController::class, 'index'])->middleware(['tenant', 'feature:dashboards'])->name('api.dashboards.index');
    Route::get('/dashboards/{code}/data', [DashboardController::class, 'data'])->middleware(['tenant', 'feature:dashboards'])->name('api.dashboards.data');

    Route::post('/admin/tenants', [TenantAdminController::class, 'store'])->middleware(['tenant', 'feature:tenant_init'])->name('api.admin.tenants.store');
    Route::put('/admin/tenants/{id}/pack-params', [TenantAdminController::class, 'packParams'])->middleware(['tenant', 'feature:tenant_init'])->name('api.admin.tenants.pack-params');
    Route::post('/admin/tenants/{id}/activate', [TenantAdminController::class, 'activate'])->middleware(['tenant', 'feature:tenant_init'])->name('api.admin.tenants.activate');
    Route::get('/admin/tenants/{id}/bootstrap-report', [TenantAdminController::class, 'bootstrapReport'])->middleware('tenant')->name('api.admin.tenants.bootstrap-report');

    Route::get('/admin/packs', [PackAdminController::class, 'index'])->middleware('tenant')->name('api.admin.packs.index');
    Route::get('/admin/packs/{packId}', [PackAdminController::class, 'show'])->middleware('tenant')->name('api.admin.packs.show');
    Route::post('/admin/tenants/{id}/pack-preview', [PackAdminController::class, 'preview'])->middleware(['tenant', 'feature:tenant_init'])->name('api.admin.tenants.pack-preview');
    Route::post('/admin/tenants/{id}/pack-install', [PackAdminController::class, 'install'])->middleware(['tenant', 'feature:tenant_init'])->name('api.admin.tenants.pack-install');
    Route::get('/admin/pack-operations/{opId}', [PackAdminController::class, 'operation'])->middleware('tenant')->name('api.admin.pack-operations.show');
    Route::get('/admin/pack-operations/{opId}/health', [PackAdminController::class, 'health'])->middleware('tenant')->name('api.admin.pack-operations.health');

    Route::post('/qa/ask', [QaController::class, 'ask'])->middleware(['tenant', 'feature:qa'])->name('api.qa.ask');
    Route::post('/qa/feedback', [QaController::class, 'feedback'])->middleware(['tenant', 'feature:qa'])->name('api.qa.feedback');

    $agentCode = '[A-Za-z0-9][A-Za-z0-9_.-]{0,31}';
    Route::get('/agents', [AgentController::class, 'index'])->middleware('tenant')->name('api.agents.index');
    Route::patch('/agents/{code}', [AgentController::class, 'update'])->middleware(['tenant', 'feature:agents'])->where('code', $agentCode)->name('api.agents.update');
    Route::post('/agents/{code}/run', [AgentController::class, 'run'])->middleware(['tenant', 'feature:agents'])->where('code', $agentCode)->name('api.agents.run');
    Route::get('/agents/{code}/versions', [AgentController::class, 'versions'])->middleware('tenant')->where('code', $agentCode)->name('api.agents.versions');
    Route::post('/agents/{code}/versions/activate', [AgentController::class, 'activateVersion'])->middleware(['tenant', 'feature:agents'])->where('code', $agentCode)->name('api.agents.versions.activate');
    Route::post('/agents/{code}/versions/rollback', [AgentController::class, 'rollbackVersion'])->middleware(['tenant', 'feature:agents'])->where('code', $agentCode)->name('api.agents.versions.rollback');

    Route::get('/agent-runs', [AgentRunController::class, 'index'])->middleware('tenant')->name('api.agent-runs.index');
    Route::get('/agent-runs/{id}', [AgentRunController::class, 'show'])->middleware('tenant')->whereNumber('id')->name('api.agent-runs.show');
    Route::post('/agent-runs/{id}/feedback', [AgentRunController::class, 'feedback'])->middleware(['tenant', 'feature:agents'])->whereNumber('id')->name('api.agent-runs.feedback');

    Route::get('/admin/tenants/{id}/pack-upgrade/preview', [PackUpgradeAdminController::class, 'preview'])->middleware(['tenant', 'feature:pack_upgrade'])->whereNumber('id')->name('api.admin.tenants.pack-upgrade.preview');
    Route::post('/admin/tenants/{id}/pack-upgrade', [PackUpgradeAdminController::class, 'upgrade'])->middleware(['tenant', 'feature:pack_upgrade'])->whereNumber('id')->name('api.admin.tenants.pack-upgrade');
    Route::post('/admin/pack-operations/{opId}/rollback', [PackUpgradeAdminController::class, 'rollback'])->middleware(['tenant', 'feature:pack_upgrade'])->whereNumber('opId')->name('api.admin.pack-operations.rollback');

    Route::get('/admin/tenants/{id}/overrides', [PackOverrideAdminController::class, 'index'])->middleware(['tenant', 'feature:pack_upgrade'])->whereNumber('id')->name('api.admin.tenants.overrides.index');
    Route::post('/admin/tenants/{id}/overrides', [PackOverrideAdminController::class, 'store'])->middleware(['tenant', 'feature:pack_upgrade'])->whereNumber('id')->name('api.admin.tenants.overrides.store');
    Route::get('/admin/tenants/{id}/overrides/{overrideId}', [PackOverrideAdminController::class, 'show'])->middleware(['tenant', 'feature:pack_upgrade'])->whereNumber('id')->whereNumber('overrideId')->name('api.admin.tenants.overrides.show');
    Route::match(['patch', 'put'], '/admin/tenants/{id}/overrides/{overrideId}', [PackOverrideAdminController::class, 'update'])->middleware(['tenant', 'feature:pack_upgrade'])->whereNumber('id')->whereNumber('overrideId')->name('api.admin.tenants.overrides.update');
    Route::delete('/admin/tenants/{id}/overrides/{overrideId}', [PackOverrideAdminController::class, 'destroy'])->middleware(['tenant', 'feature:pack_upgrade'])->whereNumber('id')->whereNumber('overrideId')->name('api.admin.tenants.overrides.destroy');
    Route::post('/admin/tenants/{id}/overrides/{overrideId}/submit', [PackOverrideAdminController::class, 'submit'])->middleware(['tenant', 'feature:pack_upgrade'])->whereNumber('id')->whereNumber('overrideId')->name('api.admin.tenants.overrides.submit');
    Route::post('/admin/tenants/{id}/overrides/{overrideId}/approve', [PackOverrideAdminController::class, 'approve'])->middleware(['tenant', 'feature:pack_upgrade'])->whereNumber('id')->whereNumber('overrideId')->name('api.admin.tenants.overrides.approve');
    Route::post('/admin/tenants/{id}/overrides/{overrideId}/activate', [PackOverrideAdminController::class, 'activate'])->middleware(['tenant', 'feature:pack_upgrade'])->whereNumber('id')->whereNumber('overrideId')->name('api.admin.tenants.overrides.activate');
    Route::post('/admin/tenants/{id}/overrides/{overrideId}/reject', [PackOverrideAdminController::class, 'reject'])->middleware(['tenant', 'feature:pack_upgrade'])->whereNumber('id')->whereNumber('overrideId')->name('api.admin.tenants.overrides.reject');
    Route::post('/admin/tenants/{id}/overrides/{overrideId}/rollback', [PackOverrideAdminController::class, 'rollback'])->middleware(['tenant', 'feature:pack_upgrade'])->whereNumber('id')->whereNumber('overrideId')->name('api.admin.tenants.overrides.rollback');

    Route::post('/admin/tenants/{id}/pack-switch', [PackSwitchAdminController::class, 'create'])->middleware(['tenant', 'feature:pack_switch'])->whereNumber('id')->name('api.admin.tenants.pack-switch');
    Route::get('/admin/tenants/{id}/pack-switch/{opId}/impact', [PackSwitchAdminController::class, 'impact'])->middleware(['tenant', 'feature:pack_switch'])->whereNumber('id')->whereNumber('opId')->name('api.admin.tenants.pack-switch.impact');
    Route::post('/admin/tenants/{id}/pack-switch/{opId}/approve', [PackSwitchAdminController::class, 'approve'])->middleware(['tenant', 'feature:pack_switch'])->whereNumber('id')->whereNumber('opId')->name('api.admin.tenants.pack-switch.approve');
    Route::post('/admin/tenants/{id}/pack-switch/{opId}/reject', [PackSwitchAdminController::class, 'reject'])->middleware(['tenant', 'feature:pack_switch'])->whereNumber('id')->whereNumber('opId')->name('api.admin.tenants.pack-switch.reject');
    Route::post('/admin/tenants/{id}/pack-switch/{opId}/freeze', [PackSwitchAdminController::class, 'freeze'])->middleware(['tenant', 'feature:pack_switch'])->whereNumber('id')->whereNumber('opId')->name('api.admin.tenants.pack-switch.freeze');
    Route::post('/admin/tenants/{id}/pack-switch/{opId}/snapshot', [PackSwitchAdminController::class, 'snapshot'])->middleware(['tenant', 'feature:pack_switch'])->whereNumber('id')->whereNumber('opId')->name('api.admin.tenants.pack-switch.snapshot');
    Route::post('/admin/tenants/{id}/pack-switch/{opId}/archive', [PackSwitchAdminController::class, 'archive'])->middleware(['tenant', 'feature:pack_switch'])->whereNumber('id')->whereNumber('opId')->name('api.admin.tenants.pack-switch.archive');
    Route::post('/admin/tenants/{id}/pack-switch/{opId}/install', [PackSwitchAdminController::class, 'install'])->middleware(['tenant', 'feature:pack_switch'])->whereNumber('id')->whereNumber('opId')->name('api.admin.tenants.pack-switch.install');
    Route::post('/admin/tenants/{id}/pack-switch/{opId}/mapping-preview', [PackSwitchAdminController::class, 'mappingPreview'])->middleware(['tenant', 'feature:pack_switch'])->whereNumber('id')->whereNumber('opId')->name('api.admin.tenants.pack-switch.mapping-preview');
    Route::post('/admin/tenants/{id}/pack-switch/{opId}/mapping', [PackSwitchAdminController::class, 'mapping'])->middleware(['tenant', 'feature:pack_switch'])->whereNumber('id')->whereNumber('opId')->name('api.admin.tenants.pack-switch.mapping');
    Route::post('/admin/tenants/{id}/pack-switch/{opId}/activate', [PackSwitchAdminController::class, 'activate'])->middleware(['tenant', 'feature:pack_switch'])->whereNumber('id')->whereNumber('opId')->name('api.admin.tenants.pack-switch.activate');
    Route::post('/admin/tenants/{id}/pack-switch/{opId}/rollback', [PackSwitchAdminController::class, 'rollback'])->middleware(['tenant', 'feature:pack_switch'])->whereNumber('id')->whereNumber('opId')->name('api.admin.tenants.pack-switch.rollback');

    Route::get('/admin/tenants/{id}/archives', [ArchiveAdminController::class, 'tenantArchives'])->middleware(['tenant', 'feature:archive'])->whereNumber('id')->name('api.admin.tenants.archives.index');
    Route::get('/admin/archives/{archive}/tables', [ArchiveAdminController::class, 'tables'])->middleware(['tenant', 'feature:archive'])->where('archive', '[A-Za-z0-9_]+')->name('api.admin.archives.tables');
    Route::post('/admin/archives/{archive}/query', [ArchiveAdminController::class, 'query'])->middleware(['tenant', 'feature:archive'])->where('archive', '[A-Za-z0-9_]+')->name('api.admin.archives.query');
    Route::post('/admin/archives/{archive}/export', [ArchiveAdminController::class, 'export'])->middleware(['tenant', 'feature:archive'])->where('archive', '[A-Za-z0-9_]+')->name('api.admin.archives.export.archive');
    Route::post('/admin/archives/{archive}/cleanup', [ArchiveAdminController::class, 'cleanup'])->middleware(['tenant', 'feature:archive'])->where('archive', '[A-Za-z0-9_]+')->name('api.admin.archives.cleanup');
    Route::get('/admin/features', [FeatureFlagAdminController::class, 'index'])->middleware('tenant')->name('api.admin.features.index');
    Route::put('/admin/features/{key}', [FeatureFlagAdminController::class, 'update'])->middleware('tenant')->where('key', '[a-z][a-z0-9_]*')->name('api.admin.features.update');
    Route::get('/admin/ops/health', [OpsHealthAdminController::class, 'health'])->middleware('tenant')->name('api.admin.ops.health');
    Route::get('/admin/audit/export', [AuditExportController::class, 'export'])->middleware('tenant')->name('api.admin.audit.export');
    Route::post('/admin/users/{id}/mfa/reset', [UserSecurityAdminController::class, 'resetMfa'])->middleware('tenant')->whereNumber('id')->name('api.admin.users.mfa.reset');
    Route::get('/admin/users/{id}/sessions', [UserSecurityAdminController::class, 'sessions'])->middleware('tenant')->whereNumber('id')->name('api.admin.users.sessions.index');
    Route::delete('/admin/users/{id}/sessions/{tokenId}', [UserSecurityAdminController::class, 'revokeSession'])->middleware('tenant')->whereNumber('id')->whereNumber('tokenId')->name('api.admin.users.sessions.destroy');

    // H5/PC business API (design 03 §3.1-§3.6): meta, dynamic entities, forms, attachments, approvals.
    Route::get('/meta/manifest', [MetaController::class, 'manifest'])->middleware('tenant')->name('api.meta.manifest');
    Route::get('/meta/forms/{form_code}', [MetaController::class, 'form'])->middleware('tenant')->name('api.meta.forms.show');
    Route::get('/meta/entities/{entity}', [MetaController::class, 'entity'])->middleware('tenant')->name('api.meta.entities.show');
    Route::get('/meta/dictionaries/{dict_code}', [MetaController::class, 'dictionary'])->middleware('tenant')->name('api.meta.dictionaries.show');
    Route::get('/meta/work-calendar', [MetaController::class, 'workCalendar'])->middleware('tenant')->name('api.meta.work-calendar');
    Route::get('/lookup/{entity}', [LookupController::class, 'show'])->middleware('tenant')->name('api.lookup.show');

    Route::get('/entities/{entity}/export', [EntityExportController::class, 'export'])->middleware('tenant')->name('api.entities.export');
    Route::get('/entities/{entity}', [EntityController::class, 'index'])->middleware('tenant')->name('api.entities.index');
    Route::post('/entities/{entity}', [EntityController::class, 'store'])->middleware('tenant')->name('api.entities.store');
    Route::get('/entities/{entity}/{id}', [EntityController::class, 'show'])->middleware('tenant')->whereNumber('id')->name('api.entities.show');
    Route::match(['patch', 'put'], '/entities/{entity}/{id}', [EntityController::class, 'update'])->middleware('tenant')->whereNumber('id')->name('api.entities.update');
    Route::delete('/entities/{entity}/{id}', [EntityController::class, 'destroy'])->middleware('tenant')->whereNumber('id')->name('api.entities.destroy');
    Route::post('/entities/{entity}/{id}/actions/{action}', [EntityController::class, 'action'])->middleware('tenant')->whereNumber('id')->name('api.entities.actions');

    Route::post('/forms/{form_code}/submit', [FormController::class, 'submit'])->middleware('tenant')->name('api.forms.submit');

    Route::post('/attachments/presign', [AttachmentController::class, 'presign'])->middleware('tenant')->name('api.attachments.presign');
    Route::post('/attachments/complete', [AttachmentController::class, 'complete'])->middleware('tenant')->name('api.attachments.complete');
    Route::post('/attachments', [AttachmentController::class, 'store'])->middleware('tenant')->name('api.attachments.store');
    Route::get('/attachments/{id}/download', [AttachmentController::class, 'download'])->middleware('tenant')->whereNumber('id')->name('api.attachments.download');
    Route::post('/attachments/{id}/preview-url', [AttachmentController::class, 'previewUrl'])->middleware('tenant')->whereNumber('id')->name('api.attachments.preview-url');
    Route::delete('/attachments/{id}', [AttachmentController::class, 'destroy'])->middleware('tenant')->whereNumber('id')->name('api.attachments.destroy');

    Route::get('/approvals/inbox', [ApprovalController::class, 'inbox'])->middleware('tenant')->name('api.approvals.inbox');
    Route::get('/approvals/outbox', [ApprovalController::class, 'outbox'])->middleware('tenant')->name('api.approvals.outbox');
    Route::post('/approvals/{businessType}/{businessId}/request', [ApprovalController::class, 'request'])->middleware('tenant')->whereNumber('businessId')->name('api.approvals.request');
    Route::post('/approvals/{businessType}/{businessId}/approve', [ApprovalController::class, 'approve'])->middleware('tenant')->whereNumber('businessId')->name('api.approvals.approve');
    Route::post('/approvals/{businessType}/{businessId}/reject', [ApprovalController::class, 'reject'])->middleware('tenant')->whereNumber('businessId')->name('api.approvals.reject');
    Route::post('/approvals/{businessType}/{businessId}/transfer', [ApprovalController::class, 'transfer'])->middleware('tenant')->whereNumber('businessId')->name('api.approvals.transfer');
    Route::post('/approvals/{businessType}/{businessId}/withdraw', [ApprovalController::class, 'withdraw'])->middleware('tenant')->whereNumber('businessId')->name('api.approvals.withdraw');
    Route::get('/approvals/{businessType}/{businessId}', [ApprovalController::class, 'show'])->middleware('tenant')->whereNumber('businessId')->name('api.approvals.show');
});
