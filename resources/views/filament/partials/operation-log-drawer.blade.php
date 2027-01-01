@if ($logsOpen)
    @php
        $logRows = $this->logRows();
    @endphp
    <div class="adm-drawer" role="dialog" aria-modal="true" aria-label="{{ __('Operation Log') }}">
        <div class="adm-drawer-panel">
            <div class="adm-drawer-header">
                <div>
                    <strong>{{ __('Operation Log') }}</strong>
                    <span class="adm-muted">{{ $logObjectType }} #{{ $logObjectId }}</span>
                </div>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="closeLogs">{{ __('Close') }}</button>
            </div>

            <div class="adm-toolbar">
                <div class="adm-field">
                    <label class="adm-label" for="adm-log-action">{{ __('Action') }}</label>
                    <input id="adm-log-action" class="adm-input" type="text" placeholder="{{ __('e.g. record.update') }}" wire:model.live="logAction">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-log-result">{{ __('Result') }}</label>
                    <select id="adm-log-result" class="adm-select" wire:model.live="logResult">
                        <option value="">{{ __('All') }}</option>
                        <option value="success">success</option>
                        <option value="error">error</option>
                        <option value="denied">denied</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-log-from">{{ __('Start Date') }}</label>
                    <input id="adm-log-from" class="adm-input" type="date" wire:model.live="logFrom">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-log-to">{{ __('End Date') }}</label>
                    <input id="adm-log-to" class="adm-input" type="date" wire:model.live="logTo">
                </div>
                <button type="button" class="adm-btn" wire:click="resetLogFilters">{{ __('Clear Filters') }}</button>
            </div>

            @if ($logRows === [])
                <div class="adm-empty">{{ __('No matching operation logs') }}</div>
            @else
                <div class="adm-stack">
                    @foreach ($logRows as $row)
                        <div class="adm-card" wire:key="log-{{ $row['id'] }}">
                            <div class="adm-row adm-between">
                                <div class="adm-row">
                                    <span class="adm-badge {{ $row['result'] === 'success' ? 'adm-badge-ok' : ($row['result'] === 'error' ? 'adm-badge-err' : 'adm-badge-warn') }}">
                                        {{ $row['result'] }}
                                    </span>
                                    <strong>{{ $row['action'] }}</strong>
                                    <span class="adm-muted">{{ $row['created_at'] }}</span>
                                </div>
                                <div class="adm-row adm-muted">
                                    <span>{{ $row['actor_type'] }} #{{ $row['actor_id'] ?? '-' }}</span>
                                    <span>{{ __('Terminal') }} {{ $row['terminal'] }}</span>
                                </div>
                            </div>
                            @if ($row['reason'])
                                <div class="adm-hint">{{ __('Reason: ') }}{{ $row['reason'] }}</div>
                            @endif
                            @if ($row['before'] !== null)
                                <div class="adm-hint" style="margin-top: 8px;">{{ __('Before (masked)') }}</div>
                                <pre class="adm-pre">{{ json_encode($row['before'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                            @endif
                            @if ($row['after'] !== null)
                                <div class="adm-hint" style="margin-top: 8px;">{{ __('After (masked)') }}</div>
                                <pre class="adm-pre">{{ json_encode($row['after'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
@endif
