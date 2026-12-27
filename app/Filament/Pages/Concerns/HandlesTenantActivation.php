<?php

namespace App\Filament\Pages\Concerns;

use App\Domain\Audit\OperationLogger;
use App\Domain\Pack\PackHealthChecker;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackOperationService;
use App\Domain\Tenancy\TenantActivationService;
use App\Models\SysTenant;

/**
 * INIT8 health self-check and INIT9 activation/bootstrap report.
 */
trait HandlesTenantActivation
{
    public function goToHealth(): void
    {
        $this->clearMessages();
        $this->stepErrors = [];

        if ($this->tenantId <= 0) {
            $this->fail('请先完成步骤 1 创建租户。');

            return;
        }

        if ($this->operationId <= 0) {
            $this->loadLatestOperation();
        }

        $this->step = 8;
        $this->runHealth();
    }

    public function runHealth(): void
    {
        if (! $this->ensurePermission('admin:pack:read', 'pack')) {
            return;
        }

        if ($this->operationId <= 0) {
            $this->loadLatestOperation();
        }

        if ($this->operationId <= 0) {
            $this->fail('尚未找到安装操作记录。');

            return;
        }

        $user = $this->user();

        try {
            $record = app(PackOperationService::class)->findVisible($this->operationId, $user);
        } catch (PackInstallException $exception) {
            $this->health = null;
            $this->fail($exception->getMessage());

            return;
        }

        $report = app(PackHealthChecker::class)->check((int) $record->tenant_id);
        $overrides = [
            'tenant_id' => $record->tenant_id,
            'pack_id' => $record->to_pack_id,
            'pack_version' => $record->to_version,
        ];

        if ((int) $user->id > 0) {
            $overrides['actor_type'] = 'human';
            $overrides['actor_id'] = (int) $user->id;
        }

        app(OperationLogger::class)->log(
            action: 'pack.health',
            objectType: 'pack_operation_record',
            objectId: (string) $record->id,
            before: null,
            after: [
                'operation_id' => $record->id,
                'tenant_id' => $record->tenant_id,
                'ok' => $report['ok'],
                'errors_count' => count($report['errors']),
            ],
            overrides: $overrides,
        );

        $this->health = $report;
        $this->step = 8;

        if ($report['ok']) {
            $this->notify('健康检查通过。');
        } else {
            $this->fail('健康检查发现 '.count($report['errors']).' 个问题。');
        }
    }

    public function goToActivation(): void
    {
        $this->clearMessages();
        $this->stepErrors = [];

        if ($this->tenantId <= 0) {
            $this->fail('请先完成步骤 1 创建租户。');

            return;
        }

        $this->step = 9;
        $this->loadBootstrap();
    }

    public function activateTenant(): void
    {
        $this->clearMessages();
        $this->stepErrors = [];

        if (! $this->ensurePermission('admin:pack:install', 'pack')) {
            return;
        }

        $tenant = $this->visibleTenant($this->tenantId);

        if (! $tenant instanceof SysTenant) {
            $this->fail('租户不存在。');

            return;
        }

        $this->step = 9;

        try {
            $result = app(TenantActivationService::class)->activate((int) $tenant->id, (int) $this->user()->id);
        } catch (PackInstallException $exception) {
            $this->stepErrors = ['__form' => array_merge([$exception->getMessage()], $exception->issues)];
            $this->fail($exception->getMessage().($exception->issues !== [] ? ' '.implode('; ', $exception->issues) : ''));

            return;
        }

        $this->activation = is_array($result['activation'] ?? null) ? $result['activation'] : null;

        if (is_array($result['health'] ?? null)) {
            $this->health = $result['health'];
        }

        $fresh = SysTenant::query()->find($tenant->id);

        if ($fresh instanceof SysTenant) {
            $this->applyTenant($fresh);
        }

        $this->loadBootstrap();
        $this->notify('租户已激活。');
    }

    public function loadBootstrap(): void
    {
        if (! $this->ensurePermission('admin:pack:read', 'pack')) {
            return;
        }

        $tenant = $this->visibleTenant($this->tenantId);

        if (! $tenant instanceof SysTenant) {
            $this->fail('租户不存在。');

            return;
        }

        try {
            $report = app(TenantActivationService::class)->bootstrapReport((int) $tenant->id);
        } catch (PackInstallException $exception) {
            $this->bootstrap = null;
            $this->fail($exception->getMessage());

            return;
        }

        $this->bootstrap = $report;
        $this->step = 9;
    }

    public function setStep(int $step): void
    {
        $this->clearMessages();
        $this->stepErrors = [];

        if (! in_array($step, self::STEPS, true)) {
            $this->fail('无效步骤。');

            return;
        }

        if ($step === 1) {
            $this->fail('租户创建后不能返回步骤 1。');

            return;
        }

        if ($this->tenantId <= 0) {
            $this->fail('请先完成步骤 1 创建租户。');

            return;
        }

        if (in_array($step, [3, 4, 5], true) && $this->packId === '') {
            $this->fail('请先选择行业包。');

            return;
        }

        if (in_array($step, [6, 8, 9], true) && $this->operationId <= 0) {
            $this->fail('请先确认并完成安装操作。');

            return;
        }

        $this->step = $step;

        match ($step) {
            3 => $this->runPreview(),
            4 => $this->loadEffectiveParams(),
            6 => $this->refreshOperation(),
            8 => $this->runHealth(),
            9 => $this->loadBootstrap(),
            default => null,
        };
    }
}
