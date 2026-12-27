<div class="adm-card">
    <h3 class="adm-section-title">步骤 9 · 激活与启动报告</h3>
    <div class="adm-hint" style="margin-top: 0;">激活前会再次执行健康自检，失败时不会切换租户/绑定状态；启动报告聚合租户、行业包、绑定、安装操作、健康检查与脱敏参数。</div>

    <div class="adm-grid" style="margin-top: 12px;">
        <div><div class="adm-muted">当前租户状态</div><div>{{ $tenant['status'] ?? '-' }}</div></div>
        <div><div class="adm-muted">当前行业包</div><div>{{ $tenant['current_pack_id'] ?? '-' }} v{{ $tenant['current_pack_version'] ?? '-' }}</div></div>
        @if (is_array($activation))
            <div><div class="adm-muted">激活结果</div><div>{{ ($activation['activated'] ?? false) ? '已激活' : '未激活' }}（{{ ($activation['idempotent'] ?? false) ? '幂等' : '首次' }}）</div></div>
            <div><div class="adm-muted">激活时间</div><div>{{ $activation['activated_at'] ?? '-' }}</div></div>
        @endif
    </div>

    <div class="adm-row" style="margin-top: 12px;">
        <button type="button" class="adm-btn adm-btn-primary" wire:click="activateTenant" wire:loading.attr="disabled" @disabled(! $canInstall)>
            {{ ($tenant['status'] ?? '') === 'active' ? '重新激活（幂等）' : '激活租户' }}
        </button>
        <button type="button" class="adm-btn" wire:click="loadBootstrap" wire:loading.attr="disabled" @disabled(! $canRead)>刷新启动报告</button>
    </div>

    @if (is_array($bootstrap))
        @php
            $bTenant = is_array($bootstrap['tenant'] ?? null) ? $bootstrap['tenant'] : [];
            $bPack = is_array($bootstrap['pack'] ?? null) ? $bootstrap['pack'] : [];
            $bBinding = is_array($bootstrap['binding'] ?? null) ? $bootstrap['binding'] : [];
            $bOperation = is_array($bootstrap['operation'] ?? null) ? $bootstrap['operation'] : [];
            $bHealth = is_array($bootstrap['health'] ?? null) ? $bootstrap['health'] : [];
            $bActivation = is_array($bootstrap['activation'] ?? null) ? $bootstrap['activation'] : [];
            $bParams = is_array($bootstrap['params'] ?? null) ? $bootstrap['params'] : [];
            $bLlm = is_array($bParams['llm'] ?? null) ? $bParams['llm'] : [];
            $bProviders = is_array($bLlm['providers'] ?? null) ? $bLlm['providers'] : [];
            $bPackResources = is_array($bPack['resources'] ?? null) ? $bPack['resources'] : [];
            $bConfig = is_array($bParams['config'] ?? null) ? $bParams['config'] : [];
            $bHealthErrors = is_array($bHealth['errors'] ?? null) ? $bHealth['errors'] : [];
        @endphp

        <div class="adm-card" style="margin-top: 14px;">
            <strong>启动报告</strong>
            <div class="adm-hint">生成时间：{{ $bootstrap['generated_at'] ?? '-' }}</div>

            <div class="adm-grid" style="margin-top: 10px;">
                <div><div class="adm-muted">租户</div><div>{{ $bTenant['name'] ?? '-' }}（{{ $bTenant['tenant_code'] ?? '-' }}）</div><div class="adm-hint" style="margin-top: 0;">状态 {{ $bTenant['status'] ?? '-' }} · 时区 {{ $bTenant['timezone'] ?? '-' }}</div></div>
                <div><div class="adm-muted">行业包</div><div>{{ $bPack['pack_id'] ?? '-' }} v{{ $bPack['version'] ?? '-' }} · {{ $bPack['name'] ?? '' }}</div><div class="adm-hint" style="margin-top: 0;">主实体 {{ $bPack['main_entity'] ?? '-' }} · 表 {{ $bPackResources['tables'] ?? 0 }} / 角色 {{ $bPackResources['roles'] ?? 0 }} / 表单 {{ $bPackResources['forms'] ?? 0 }} / 自动化 {{ $bPackResources['automations'] ?? 0 }}</div></div>
                <div><div class="adm-muted">绑定</div><div>{{ $bBinding['pack_id'] ?? '-' }} v{{ $bBinding['pack_version'] ?? '-' }} · {{ $bBinding['binding_status'] ?? '-' }}</div><div class="adm-hint" style="margin-top: 0;">schema {{ $bBinding['schema_name'] ?? '-' }} · 配置键 {{ is_array($bBinding['config_keys'] ?? null) ? implode(', ', array_map('strval', $bBinding['config_keys'])) : '-' }}</div></div>
                <div><div class="adm-muted">安装操作</div><div>{{ $bOperation !== [] ? '#'.($bOperation['id'] ?? '-').' '.($bOperation['status'] ?? '-') : '无' }}</div></div>
                <div><div class="adm-muted">健康检查</div><div>{{ ($bHealth['ok'] ?? false) ? '通过' : '未通过' }}（问题 {{ count($bHealthErrors) }}）</div></div>
                <div><div class="adm-muted">激活</div><div>{{ ($bActivation['activated'] ?? false) ? '已激活' : '未激活' }} · {{ $bActivation['tenant_status'] ?? '-' }}</div><div class="adm-hint" style="margin-top: 0;">{{ $bActivation['activated_at'] ?? '-' }}</div></div>
                <div><div class="adm-muted">参数</div><div>时区 {{ $bParams['timezone'] ?? '-' }}</div><div class="adm-hint" style="margin-top: 0;">编码前缀 {{ json_encode($bParams['coding_prefixes'] ?? [], JSON_UNESCAPED_UNICODE) }} · 附件 {{ json_encode($bParams['attachment'] ?? [], JSON_UNESCAPED_UNICODE) }}</div></div>
                <div><div class="adm-muted">配置键</div><div class="adm-code">{{ $bConfig !== [] ? implode(', ', array_map('strval', array_keys($bConfig))) : '-' }}</div></div>
            </div>

            @if ($bLlm !== [])
                <div class="adm-hint" style="margin-top: 10px;">
                    LLM 默认提供方：{{ $bLlm['default_provider'] ?? '-' }}
                    @foreach ($bProviders as $providerName => $provider)
                        @if (is_array($provider))
                            · {{ $providerName }}: {{ $provider['model'] ?? '-' }}（密钥 {{ ($provider['has_api_key'] ?? false) ? '已配置 '.($provider['api_key_masked'] ?? '****') : '未配置' }}）
                        @endif
                    @endforeach
                </div>
            @endif

            @if ($bHealthErrors !== [])
                <div class="adm-flash-err" style="margin-top: 10px;">
                    @foreach ($bHealthErrors as $issue)
                        <div>{{ is_scalar($issue) ? $issue : json_encode($issue, JSON_UNESCAPED_UNICODE) }}</div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif
</div>
