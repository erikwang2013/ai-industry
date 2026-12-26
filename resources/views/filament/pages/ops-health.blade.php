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
                    运维健康
                    @if (is_array($report) && isset($report['status']))
                        <span class="adm-badge {{ $report['status'] === 'ok' ? 'adm-badge-ok' : ($report['status'] === 'critical' ? 'adm-badge-err' : 'adm-badge-warn') }}">{{ strtoupper((string) $report['status']) }}</span>
                    @endif
                </h2>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="refreshHealth">刷新</button>
            </div>
            @if (is_array($report) && isset($report['time']))
                <div class="adm-hint">版本 {{ $report['version'] ?? '-' }} · 环境 {{ $report['environment'] ?? '-' }} · 检查时间 {{ $report['time'] ?? '-' }}</div>
            @endif
        </div>

        @if (! is_array($report) || ! isset($report['checks']))
            <div class="adm-card"><div class="adm-empty">暂无健康检查结果。</div></div>
        @else
            <div class="adm-card">
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>检查项</th>
                                <th>状态</th>
                                <th>说明</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['checks'] as $check)
                                <tr wire:key="ops-check-{{ $check['key'] ?? 'unknown' }}">
                                    <td><span class="adm-code">{{ $check['key'] ?? '-' }}</span></td>
                                    <td>
                                        <span class="adm-badge {{ ($check['status'] ?? '') === 'ok' ? 'adm-badge-ok' : (($check['status'] ?? '') === 'critical' ? 'adm-badge-err' : 'adm-badge-warn') }}">{{ strtoupper((string) ($check['status'] ?? '-')) }}</span>
                                    </td>
                                    <td>{{ $check['message'] ?? '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="adm-card">
                <h2 class="adm-section-title">指标</h2>
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>指标</th>
                                <th>值</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach (($report['metrics'] ?? []) as $name => $value)
                                <tr wire:key="ops-metric-{{ $name }}">
                                    <td><span class="adm-code">{{ $name }}</span></td>
                                    <td>{{ $value }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
