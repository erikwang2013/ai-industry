<div class="adm-card">
    <h3 class="adm-section-title">步骤 8 · 健康检查报告</h3>
    <div class="adm-hint" style="margin-top: 0;">只读自检 schema、表、列、索引、约束、角色、定义、字典与配置；审计动作 pack.health。</div>

    @if (! is_array($health))
        <div class="adm-row" style="margin-top: 12px;">
            <button type="button" class="adm-btn adm-btn-primary" wire:click="runHealth" wire:loading.attr="disabled" @disabled(! $canRead)>执行健康检查</button>
        </div>
    @else
        @php
            $healthOk = ($health['ok'] ?? false) === true;
            $checks = is_array($health['checks'] ?? null) ? $health['checks'] : [];
            $healthErrors = is_array($health['errors'] ?? null) ? $health['errors'] : [];
        @endphp

        <div class="adm-row" style="margin-top: 12px;">
            <span class="adm-badge {{ $healthOk ? 'adm-badge-ok' : 'adm-badge-err' }}">{{ $healthOk ? '健康检查通过' : '健康检查失败' }}</span>
            <span class="adm-badge">{{ $health['pack_id'] ?? '-' }} v{{ $health['pack_version'] ?? '-' }}</span>
            <span class="adm-badge adm-badge-muted">binding: {{ $health['binding_status'] ?? '-' }}</span>
            <span class="adm-muted">检查时间：{{ $health['checked_at'] ?? '-' }}</span>
        </div>

        @if ($healthErrors !== [])
            <div class="adm-flash-err" style="margin-top: 10px;">
                @foreach ($healthErrors as $issue)
                    <div>{{ is_scalar($issue) ? $issue : json_encode($issue, JSON_UNESCAPED_UNICODE) }}</div>
                @endforeach
            </div>
        @endif

        <div class="adm-table-wrap" style="margin-top: 12px;">
            <table class="adm-table">
                <thead><tr><th>检查项</th><th>结果</th><th>详情</th></tr></thead>
                <tbody>
                    @forelse ($checks as $check)
                        @php $check = is_array($check) ? $check : []; @endphp
                        <tr>
                            <td class="adm-code">{{ $check['name'] ?? '' }}</td>
                            <td>
                                <span class="adm-badge {{ ($check['ok'] ?? false) ? 'adm-badge-ok' : 'adm-badge-err' }}">
                                    {{ ($check['ok'] ?? false) ? '通过' : '失败' }}
                                </span>
                            </td>
                            <td>{{ $check['detail'] ?? '-' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3">无检查项</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="adm-row" style="margin-top: 14px;">
            <button type="button" class="adm-btn" wire:click="runHealth" wire:loading.attr="disabled" @disabled(! $canRead)>重新检查</button>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="goToActivation" wire:loading.attr="disabled" @disabled(! $canRead)>
                下一步：激活与启动报告（步骤 9）
            </button>
        </div>
    @endif
</div>
