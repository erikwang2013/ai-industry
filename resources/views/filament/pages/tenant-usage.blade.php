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
                    {{ __('Tenant Usage') }}
                    @if (is_array($usage) && isset($usage['status']))
                        <span class="adm-badge {{ ($usage['status'] ?? '') === 'ok' ? 'adm-badge-ok' : (($usage['status'] ?? '') === 'critical' ? 'adm-badge-err' : 'adm-badge-warn') }}">{{ strtoupper((string) $usage['status']) }}</span>
                    @endif
                </h2>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="refreshUsage">{{ __('Refresh') }}</button>
            </div>
            <div class="adm-hint">
                {{ __('Tenant: ') }}{{ $usage['tenant_name'] ?? '-' }}({{ $usage['tenant_code'] ?? '-' }} / #{{ $usage['tenant_id'] ?? '-' }}{{ __(') · Alert threshold') }} {{ $usage['warn_percent'] ?? 80 }}%
            </div>
            <div class="adm-hint">{{ __('Usage is read-only and does not block business operations; soft quotas can be set in System Parameters') }} <code>quota.&lt;metric&gt;</code>{{ __('(0 = unlimited), see defaults in') }} <code>config/tenancy.php</code>. </div>
        </div>

        <div class="adm-card">
            <h2 class="adm-section-title">{{ __('Usage & Quota') }}</h2>
            @if (($usage['items'] ?? []) === [])
                <div class="adm-empty">{{ __('No usage data.') }}</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>{{ __('Metric') }}</th>
                                <th>{{ __('Used') }}</th>
                                <th>{{ __('Quota') }}</th>
                                <th>{{ __('Usage') }}</th>
                                <th>{{ __('Status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($usage['items'] as $item)
                                <tr wire:key="usage-{{ $item['key'] }}">
                                    <td>{{ $item['label'] }} <span class="adm-muted adm-code">{{ $item['key'] }}</span></td>
                                    <td>{{ $item['used'] }} {{ $item['unit'] }}</td>
                                    <td>{{ $item['limit'] > 0 ? $item['limit'].' '.$item['unit'] : __('Any') }}</td>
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
