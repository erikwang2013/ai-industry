<div class="adm-card">
    <h3 class="adm-section-title">INIT4 行业包参数</h3>
    <div class="adm-hint" style="margin-top: 0;">参数通过 TenantPackParamsService 写入租户配置并记录 tenant.pack_params 审计。LLM 密钥请使用 llm.providers 结构，回显时会脱敏；INIT4 可跳过。</div>

    <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
        <div class="adm-field">
            <label class="adm-label" for="wz-params-timezone">租户时区</label>
            <input id="wz-params-timezone" class="adm-input" type="text" wire:model="paramsTimezone">
            @foreach ($stepErrors['timezone'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-params-json">扩展参数（JSON 对象）</label>
            <textarea id="wz-params-json" class="adm-textarea" rows="8" wire:model="paramsJson"></textarea>
            <div class="adm-hint">支持 config / coding_prefixes / attachment / notification_channels / retention / llm_redaction / approvers / approval_routes。示例：{"config":{"threshold.scan_interval_min":15},"attachment":{"max_mb":30,"max_count":5}}</div>
            @foreach ($stepErrors['params'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
            @foreach ($stepErrors['payload'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
            @foreach ($stepErrors['config'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
    </div>

    @if ($appliedParams !== [])
        <div class="adm-flash-ok" style="margin-top: 10px;">已应用参数：{{ implode(', ', $appliedParams) }}</div>
    @endif

    @if (is_array($paramsEffective))
        @php
            $effectiveConfig = is_array($paramsEffective['config'] ?? null) ? $paramsEffective['config'] : [];
            $effectiveDefaults = is_array($paramsEffective['defaults'] ?? null) ? $paramsEffective['defaults'] : [];
        @endphp
        <div class="adm-card" style="margin-top: 12px;">
            <strong>当前生效配置摘要</strong>
            <div class="adm-grid" style="margin-top: 8px;">
                <div><div class="adm-muted">时区</div><div>{{ $paramsEffective['timezone'] ?? '-' }}</div></div>
                <div><div class="adm-muted">编码前缀</div><div class="adm-code">{{ json_encode($paramsEffective['coding_prefixes'] ?? [], JSON_UNESCAPED_UNICODE) }}</div></div>
                <div><div class="adm-muted">附件限制</div><div class="adm-code">{{ json_encode($paramsEffective['attachment'] ?? [], JSON_UNESCAPED_UNICODE) }}</div></div>
                <div><div class="adm-muted">通知渠道</div><div>{{ is_array($paramsEffective['notification_channels'] ?? null) ? implode(', ', array_map('strval', $paramsEffective['notification_channels'])) : '-' }}</div></div>
                <div><div class="adm-muted">保留天数</div><div class="adm-code">{{ json_encode($paramsEffective['retention'] ?? [], JSON_UNESCAPED_UNICODE) }}</div></div>
                <div><div class="adm-muted">默认阈值</div><div>附件 {{ $effectiveDefaults['attachment_max_mb'] ?? '-' }} MB / 扫描 {{ $effectiveDefaults['scan_interval_min'] ?? '-' }} 分钟</div></div>
                <div><div class="adm-muted">已写入配置键</div><div class="adm-code">{{ implode(', ', array_map('strval', array_keys($effectiveConfig))) ?: '-' }}</div></div>
            </div>
        </div>
    @endif

    <div class="adm-row" style="margin-top: 14px;">
        <button type="button" class="adm-btn" wire:click="saveParams" wire:loading.attr="disabled" @disabled(! $canInstall)>保存参数</button>
        <button type="button" class="adm-btn adm-btn-primary" wire:click="goToConfirm" wire:loading.attr="disabled">
            下一步：确认安装（INIT5）
        </button>
    </div>
</div>
