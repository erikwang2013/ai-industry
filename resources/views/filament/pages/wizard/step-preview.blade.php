<div class="adm-card">
    <h3 class="adm-section-title">步骤 3 · 安装预览报告</h3>
    <div class="adm-hint" style="margin-top: 0;">预览通过 PackInstaller 在临时 schema 中校验 DDL，不产生持久化副作用；审计动作 pack.preview。</div>

    @if (! is_array($preview))
        <div class="adm-row" style="margin-top: 12px;">
            <button type="button" class="adm-btn adm-btn-primary" wire:click="runPreview" wire:loading.attr="disabled" @disabled(! $canRead)>
                生成预览报告
            </button>
        </div>
    @else
        @php
            $pack = is_array($preview['pack'] ?? null) ? $preview['pack'] : [];
            $ddl = is_array($preview['ddl'] ?? null) ? $preview['ddl'] : [];
            $tables = is_array($ddl['tables'] ?? null) ? $ddl['tables'] : [];
            $resources = is_array($preview['resources'] ?? null) ? $preview['resources'] : [];
            $defaults = is_array($preview['defaults'] ?? null) ? $preview['defaults'] : [];
            $conflicts = is_array($preview['conflicts'] ?? null) ? $preview['conflicts'] : [];
            $rollbacks = is_array($preview['rollbacks'] ?? null) ? $preview['rollbacks'] : [];
            $compatible = ($preview['compatible'] ?? false) === true;
        @endphp

        <div class="adm-row" style="margin-top: 12px;">
            <span class="adm-badge {{ $compatible ? 'adm-badge-ok' : 'adm-badge-err' }}">{{ $compatible ? '兼容可安装' : '存在冲突' }}</span>
            <span class="adm-badge">{{ $pack['pack_id'] ?? '' }} v{{ $pack['version'] ?? '' }}</span>
            <span class="adm-code">{{ $pack['checksum'] ?? '' }}</span>
        </div>

        @if ($conflicts !== [])
            <div class="adm-flash-err" style="margin-top: 10px;">
                @foreach ($conflicts as $conflict)
                    <div>{{ is_scalar($conflict) ? $conflict : json_encode($conflict, JSON_UNESCAPED_UNICODE) }}</div>
                @endforeach
            </div>
        @endif

        <div class="adm-grid" style="margin-top: 12px;">
            <div><div class="adm-muted">目标 Schema</div><div class="adm-code">{{ $ddl['schema'] ?? '-' }}</div></div>
            <div><div class="adm-muted">预计耗时</div><div>{{ $ddl['estimated_duration_ms'] ?? 0 }} ms</div></div>
            <div><div class="adm-muted">资源</div><div>角色 {{ $resources['roles'] ?? 0 }} / 表单 {{ $resources['forms'] ?? 0 }} / 自动化 {{ $resources['automations'] ?? 0 }} / Agent {{ $resources['agents'] ?? 0 }} / 看板 {{ $resources['dashboards'] ?? 0 }} / 字典 {{ $resources['dictionaries'] ?? 0 }} / 种子 {{ $resources['seed_rows'] ?? 0 }}</div></div>
            <div><div class="adm-muted">默认参数</div><div>时区 {{ $defaults['timezone'] ?? '-' }} / 附件 {{ $defaults['attachment_max_mb'] ?? '-' }} MB / 扫描间隔 {{ $defaults['scan_interval_min'] ?? '-' }} 分钟</div></div>
        </div>

        <h4 class="adm-section-title" style="margin-top: 14px;">DDL 表（{{ count($tables) }}）</h4>
        <div class="adm-table-wrap">
            <table class="adm-table">
                <thead><tr><th>表名</th><th>列数</th><th>索引数</th><th>唯一约束</th></tr></thead>
                <tbody>
                    @forelse ($tables as $table)
                        <tr>
                            <td>{{ $table['name'] ?? '' }}</td>
                            <td>{{ $table['columns'] ?? 0 }}</td>
                            <td>{{ $table['indexes'] ?? 0 }}</td>
                            <td>{{ $table['unique'] ?? 0 }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4">无 DDL 表</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <h4 class="adm-section-title" style="margin-top: 14px;">回滚计划</h4>
        <ul style="margin: 6px 0 0; padding-left: 18px; font-size: 13px;">
            @forelse ($rollbacks as $item)
                <li class="adm-code">{{ is_scalar($item) ? $item : json_encode($item, JSON_UNESCAPED_UNICODE) }}</li>
            @empty
                <li class="adm-muted">无</li>
            @endforelse
        </ul>

        <div class="adm-row" style="margin-top: 14px;">
            <button type="button" class="adm-btn" wire:click="runPreview" wire:loading.attr="disabled" @disabled(! $canRead)>重新预览</button>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="goToParams" wire:loading.attr="disabled" @disabled(! $compatible)>
                下一步：配置包参数（步骤 4）
            </button>
        </div>
    @endif
</div>
