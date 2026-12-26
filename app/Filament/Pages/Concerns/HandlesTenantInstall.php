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
            $this->fail('租户不存在。');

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

        $this->notify('包参数已保存：'.($this->appliedParams !== [] ? implode(', ', $this->appliedParams) : '-'));
    }

    public function goToConfirm(): void
    {
        $this->clearMessages();
        $this->stepErrors = [];

        if ($this->tenantId <= 0) {
            $this->fail('请先完成 INIT1 创建租户。');

            return;
        }

        if ($this->packId === '') {
            $this->fail('请先选择行业包。');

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
            $this->fail($tenant instanceof SysTenant ? '请先选择行业包。' : '租户不存在。');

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
        $this->step = 6;
        $this->refreshOperation();
        $this->notify($this->replayed ? '已确认安装（幂等重放，未重复派发任务）。' : '安装任务已确认并提交异步执行。');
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
            $this->fail('尚未找到安装操作记录。');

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
            $this->stepErrors = ['params' => ['参数必须是合法 JSON 对象。']];
            $this->fail('参数必须是合法 JSON 对象。');

            return null;
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            $this->stepErrors = ['params' => ['参数必须是 JSON 对象。']];
            $this->fail('参数必须是 JSON 对象。');

            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
