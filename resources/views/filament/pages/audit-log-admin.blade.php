<x-filament-panels::page>
    <div class="adm-stack">
        @if ($notice)
            <div class="adm-flash-ok">{{ $notice }}</div>
        @endif
        @if ($errorMessage)
            <div class="adm-flash-err">{{ $errorMessage }}</div>
        @endif
        @if ($loadError)
            <div class="adm-flash-err">{{ $loadError }}</div>
        @endif

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">{{ __('Audit Logs (total') }} {{ $total }} {{ __(' records, showing the latest') }} {{ $limit }} {{ __(' records)') }}</h2>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="resetFilters">{{ __('Reset Filters') }}</button>
            </div>
            <div class="adm-toolbar" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-audit-action">{{ __('Action Prefix') }}</label>
                    <input id="adm-audit-action" class="adm-input" type="search" wire:model.live.debounce.300ms="filterAction" placeholder="{{ __('Enter action prefix') }}">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-audit-object">{{ __('Object Type') }}</label>
                    <input id="adm-audit-object" class="adm-input" type="search" wire:model.live.debounce.300ms="filterObjectType" placeholder="{{ __('e.g. sys_user') }}">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-audit-result">{{ __('Result') }}</label>
                    <select id="adm-audit-result" class="adm-select" wire:model.live="filterResult">
                        <option value="">{{ __('All') }}</option>
                        <option value="success">success</option>
                        <option value="denied">denied</option>
                        <option value="error">error</option>
                    </select>
                </div>
            </div>
            <div class="adm-hint">{{ __('Audit logs are append-only; this page shows current tenant logs read-only with sensitive fields shown as [REDACTED] per audit redaction rules. For NDJSON export use') }} <code>/api/v1/admin/audit/export</code> {{ __('or') }} <code>php artisan audit:export</code>. </div>
        </div>

        <div class="adm-card">
            @if ($rows === [])
                <div class="adm-empty">{{ __('No audit logs.') }}</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>{{ __('Time') }}</th>
                                <th>{{ __('Operator') }}</th>
                                <th>{{ __('Terminal') }}</th>
                                <th>{{ __('Action') }}</th>
                                <th>{{ __('Object') }}</th>
                                <th>{{ __('Result') }}</th>
                                <th>{{ __('Reason') }}</th>
                                <th>{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="audit-row-{{ $row['id'] }}">
                                    <td>{{ $row['created_at'] ?? '-' }}</td>
                                    <td>{{ $row['actor'] }}</td>
                                    <td>{{ $row['terminal'] }}</td>
                                    <td><span class="adm-code">{{ $row['action'] }}</span></td>
                                    <td>{{ $row['object'] }}</td>
                                    <td>
                                        <span class="adm-badge {{ $row['result'] === 'success' ? 'adm-badge-ok' : ($row['result'] === 'error' ? 'adm-badge-err' : 'adm-badge-warn') }}">{{ $row['result'] }}</span>
                                    </td>
                                    <td>{{ $row['reason'] ?? '-' }}</td>
                                    <td><button type="button" class="adm-btn adm-btn-sm" wire:click="select({{ $row['id'] }})">{{ __('Details') }}</button></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        @if (is_array($detail))
            <div class="adm-card">
                <div class="adm-row adm-between">
                    <h2 class="adm-section-title" style="margin: 0;">{{ __('Log Details #') }}{{ $detail['id'] }}</h2>
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="closeDetail">{{ __('Close') }}</button>
                </div>
                <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
                    <div><div class="adm-muted">{{ __('Time') }}</div><div>{{ $detail['created_at'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Operator') }}</div><div>{{ $detail['actor_type'] }} / {{ $detail['actor_id'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Terminal / IP') }}</div><div>{{ $detail['terminal'] }} / {{ $detail['ip'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Action / Result') }}</div><div>{{ $detail['action'] }} / {{ $detail['result'] }}</div></div>
                    <div><div class="adm-muted">{{ __('Object') }}</div><div>{{ $detail['object_type'] }} / {{ $detail['object_id'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Request ID') }}</div><div class="adm-code">{{ $detail['request_id'] }}</div></div>
                    <div><div class="adm-muted">{{ __('Reason') }}</div><div>{{ $detail['reason'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Business Number') }}</div><div>{{ $detail['business_no'] ?? '-' }}</div></div>
                </div>
                <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
                    <div><div class="adm-label">{{ __('Before') }}</div><pre class="adm-code" style="white-space: pre-wrap; word-break: break-word;">{{ $detail['before_json'] ?: '-' }}</pre></div>
                    <div><div class="adm-label">{{ __('After') }}</div><pre class="adm-code" style="white-space: pre-wrap; word-break: break-word;">{{ $detail['after_json'] ?: '-' }}</pre></div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
