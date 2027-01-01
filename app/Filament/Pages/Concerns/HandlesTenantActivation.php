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
            $this->fail(__('Complete step 1 to create a tenant first.'));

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
            $this->fail(__('Installation operation record not found yet.'));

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
            $this->notify(__('Health check passed.'));
        } else {
            $this->fail(__('Health check found ').count($report['errors']).__(' issue(s).'));
        }
    }

    public function goToActivation(): void
    {
        $this->clearMessages();
        $this->stepErrors = [];

        if ($this->tenantId <= 0) {
            $this->fail(__('Complete step 1 to create a tenant first.'));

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
            $this->fail(__('Tenant not found.'));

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
        $this->notify(__('Tenant activated.'));
    }

    public function loadBootstrap(): void
    {
        if (! $this->ensurePermission('admin:pack:read', 'pack')) {
            return;
        }

        $tenant = $this->visibleTenant($this->tenantId);

        if (! $tenant instanceof SysTenant) {
            $this->fail(__('Tenant not found.'));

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
            $this->fail(__('Invalid step.'));

            return;
        }

        if ($step === 1) {
            $this->fail(__('Cannot return to step 1 after the tenant is created.'));

            return;
        }

        if ($this->tenantId <= 0) {
            $this->fail(__('Complete step 1 to create a tenant first.'));

            return;
        }

        if (in_array($step, [3, 4, 5], true) && $this->packId === '') {
            $this->fail(__('Please select an industry pack first.'));

            return;
        }

        if (in_array($step, [6, 8, 9], true) && $this->operationId <= 0) {
            $this->fail(__('Please confirm and complete the installation first.'));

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
