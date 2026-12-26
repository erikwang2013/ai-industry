<x-filament-panels::page>
    <div class="adm-stack">
        @if ($notice)
            <div class="adm-flash-ok">{{ $notice }}</div>
        @endif
        @if ($errorMessage)
            <div class="adm-flash-err">{{ $errorMessage }}</div>
        @endif

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">
                    租户用量
                    @if (is_array($usage) && isset($usage['status']))
                        <span class="adm-badge {{ ($usage['status'] ?? '') === 'ok' ? 'adm-badge-ok' : (($usage['status'] ?? '') === 'critical' ? 'adm-badge-err' : 'adm-badge-warn') }}">{{ strtoupper((string) $usage['status']) }}</span>
                    @endif
                </h2>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="refreshUsage">刷新</button>
            </div>
            <div class="adm-hint">
                租户：{{ $usage['tenant_name'] ?? '-' }}（{{ $usage['tenant_code'] ?? '-' }} / #{{ $usage['tenant_id'] ?? '-' }}） · 告警阈值 {{ $usage['warn_percent'] ?? 80 }}%
            </div>
            <div class="adm-hint">用量为只读统计，不阻断业务；软配额可在「系统参数」设置 <code>quota.&lt;metric&gt;</code>（0 = 不限制），默认值见 <code>config/tenancy.php</code>。</div>
        </div>

        <div class="adm-card">
            <h2 class="adm-section-title">用量与配额</h2>
            @if (($usage['items'] ?? []) === [])
                <div class="adm-empty">暂无用量数据。</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>指标</th>
                                <th>已用</th>
                                <th>配额</th>
                                <th>使用率</th>
                                <th>状态</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($usage['items'] as $item)
                                <tr wire:key="usage-{{ $item['key'] }}">
                                    <td>{{ $item['label'] }} <span class="adm-muted adm-code">{{ $item['key'] }}</span></td>
                                    <td>{{ $item['used'] }} {{ $item['unit'] }}</td>
                                    <td>{{ $item['limit'] > 0 ? $item['limit'].' '.$item['unit'] : '不限' }}</td>
                                    <td>{{ $item['percent'] !== null ? $item['percent'].'%' : '-' }}</td>
                                    <td>
                                        <span class="adm-badge {{ $item['status'] === 'ok' ? 'adm-badge-ok' : ($item['status'] === 'critical' ? 'adm-badge-err' : 'adm-badge-warn') }}">{{ strtoupper((string) $item['status']) }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</x-filament-panels::page>
