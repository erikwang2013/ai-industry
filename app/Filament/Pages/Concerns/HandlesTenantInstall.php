<?php

namespace App\Filament\Pages\Concerns;

use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackOperationService;
use App\Domain\Pack\TenantPackInstallService;
use App\Domain\Tenancy\TenantPackParamsService;
use App\Models\SysTenant;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * INIT4 pack params, INIT5 install confirmation and INIT6 operation progress.
 */
trait HandlesTenantInstall
{
    public function saveParams(): void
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

        $decoded = $this->decodeParams();

        if ($decoded === null) {
            return;
        }

        $input = $decoded;
        $timezone = trim($this->paramsTimezone);

        if ($timezone !== '') {
            $input['timezone'] = $timezone;
        }

        if ($this->packId !== '') {
            $input['pack_id'] = $this->packId;
        }

        try {
            $result = app(TenantPackParamsService::class)->update($tenant, $input, (int) $this->user()->id);
        } catch (ValidationException $exception) {
            $this->stepErrors = $exception->errors();
            $this->fail($this->firstError($this->stepErrors));

            return;
        } catch (Throwable $exception) {
            $this->fail($exception->getMessage());

            return;
        }

        $applied = is_array($result['applied'] ?? null) ? $result['applied'] : [];
        $this->appliedParams = array_values(array_filter($applied, 'is_string'));
        $this->paramsEffective = is_array($result['effective'] ?? null) ? $result['effective'] : null;
        $this->installParams = $this->installableParams($decoded);
        $fresh = SysTenant::query()->find($tenant->id);

        if ($fresh instanceof SysTenant) {
            $this->applyTenant($fresh);
        }

        $this->notify(__('Pack parameters saved: ').($this->appliedParams !== [] ? implode(', ', $this->appliedParams) : '-'));
    }

    public function goToConfirm(): void
    {
        $this->clearMessages();
        $this->stepErrors = [];

        if ($this->tenantId <= 0) {
            $this->fail(__('Complete step 1 to create a tenant first.'));

            return;
        }

        if ($this->packId === '') {
            $this->fail(__('Please select an industry pack first.'));

            return;
        }

        if ($this->idempotencyKey === '') {
            $this->idempotencyKey = (string) Str::uuid();
        }

        $this->step = 5;
    }

    public function confirmInstall(): void
    {
        $this->clearMessages();
        $this->stepErrors = [];

        if (! $this->ensurePermission('admin:pack:install', 'pack')) {
            return;
        }

        $tenant = $this->visibleTenant($this->tenantId);

        if (! $tenant instanceof SysTenant || $this->packId === '') {
            $this->fail($tenant instanceof SysTenant ? __('Please select an industry pack first.') : __('Tenant not found.'));

            return;
        }

        if ($this->idempotencyKey === '') {
            $this->idempotencyKey = (string) Str::uuid();
        }

        try {
            $result = app(TenantPackInstallService::class)->confirm($tenant, [
                'pack_id' => $this->packId,
                'version' => $this->packVersion !== '' ? $this->packVersion : null,
                'params' => $this->installParams,
                'idempotency_key' => $this->idempotencyKey,
            ], (int) $this->user()->id);
        } catch (ValidationException $exception) {
            $this->stepErrors = $exception->errors();
            $this->fail($this->firstError($this->stepErrors));

            return;
        } catch (PackInstallException $exception) {
            $this->stepErrors = ['__form' => array_merge([$exception->getMessage()], $exception->issues)];
            $this->fail($exception->getMessage().($exception->issues !== [] ? ' '.implode('; ', $exception->issues) : ''));

            return;
        }

        $this->replayed = (bool) $result['replayed'];
        $this->operationId = (int) $result['operation']->id;

        // A failed operation must not pin the idempotency key: rotate it so
        // clicking confirm again starts a real retry instead of replaying the
        // failed operation. Successful/pending replays keep the key so double
        // clicks stay idempotent.
        $operationStatus = is_string($result['operation']->status ?? null) ? $result['operation']->status : '';
        $failedReplay = $this->replayed && $operationStatus === 'failed';

        if ($failedReplay) {
            $this->idempotencyKey = '';
        }

        $this->step = 6;
        $this->refreshOperation();

        if ($failedReplay) {
            $this->notify(__('The previous installation failed; the confirmation token was reset. Click confirm install again to retry.'));
        } else {
            $this->notify($this->replayed ? __('Installation confirmed (idempotent replay; no duplicate job dispatched).') : __('Installation confirmed and submitted for async execution.'));
        }
    }

    public function refreshOperation(): void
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

        try {
            $record = app(PackOperationService::class)->findVisible($this->operationId, $this->user());
        } catch (PackInstallException $exception) {
            $this->fail($exception->getMessage());
            $this->operation = null;

            return;
        }

        $this->operation = app(PackOperationService::class)->serialize($record);
    }

    protected function loadEffectiveParams(): void
    {
        if ($this->paramsEffective !== null || $this->tenantId <= 0) {
            return;
        }

        try {
            $this->paramsEffective = app(TenantPackParamsService::class)->effectiveSummary($this->tenantId);
        } catch (Throwable) {
            $this->paramsEffective = null;
        }
    }

    /**
     * LLM config is saved through TenantPackParamsService in INIT4 and is
     * rejected by install-param validation, so drop it before INIT5 confirm.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function installableParams(array $params): array
    {
        if (! isset($params['config']) || ! is_array($params['config'])) {
            return $params;
        }

        $config = [];
        foreach ($params['config'] as $key => $value) {
            if (is_string($key) && str_starts_with($key, 'llm.')) {
                continue;
            }
            $config[$key] = $value;
        }

        if ($config === []) {
            unset($params['config']);
        } else {
            $params['config'] = $config;
        }

        return $params;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeParams(): ?array
    {
        $raw = trim($this->paramsJson);
        $raw = $raw === '' ? '{}' : $raw;
        $decoded = json_decode($raw, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->stepErrors = ['params' => [__('Parameters must be valid JSON objects.')]];
            $this->fail(__('Parameters must be valid JSON objects.'));

            return null;
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            $this->stepErrors = ['params' => [__('Parameters must be JSON objects.')]];
            $this->fail(__('Parameters must be JSON objects.'));

            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
