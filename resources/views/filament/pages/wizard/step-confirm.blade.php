<div class="adm-card">
    <h3 class="adm-section-title">INIT5 确认安装</h3>
    <div class="adm-hint" style="margin-top: 0;">确认后通过 TenantPackInstallService 创建 pending 安装操作、写入 pack.install.confirm 审计并派发 PackInstallJob 异步执行；相同幂等键会重放已有操作。</div>

    <div class="adm-grid" style="margin-top: 12px;">
        <div><div class="adm-muted">租户</div><div>{{ $tenant['name'] ?? '' }}（{{ $tenant['tenant_code'] ?? '' }}）</div></div>
        <div><div class="adm-muted">租户状态</div><div>{{ $tenant['status'] ?? '' }}</div></div>
        <div><div class="adm-muted">行业包</div><div>{{ $packId }} v{{ $packVersion }}</div></div>
        <div><div class="adm-muted">参数键</div><div class="adm-code">{{ implode(', ', array_map('strval', array_keys($installParams))) ?: '无' }}</div></div>
    </div>

    <div class="adm-field" style="margin-top: 12px;">
        <label class="adm-label" for="wz-idempotency-key">幂等键</label>
        <input id="wz-idempotency-key" class="adm-input adm-code" type="text" wire:model="idempotencyKey">
        @foreach ($stepErrors['idempotency_key'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        @foreach ($stepErrors['pack_id'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        @foreach ($stepErrors['params'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        <div class="adm-hint">异步任务执行进度请在 INIT6 查看（可按刷新或自动轮询）。</div>
    </div>

    <div class="adm-row" style="margin-top: 14px;">
        <button type="button" class="adm-btn adm-btn-primary" wire:click="confirmInstall" wire:loading.attr="disabled" @disabled(! $canInstall)>
            确认安装并派发任务
        </button>
    </div>
</div>
