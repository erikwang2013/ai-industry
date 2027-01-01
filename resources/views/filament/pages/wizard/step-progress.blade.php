<div class="adm-card">
    <h3 class="adm-section-title">{{ __('Step 6 · Installation Progress & Logs') }}</h3>
    <div class="adm-hint" style="margin-top: 0;">{{ __('Reads installation operation records visible to the current tenant; paths are redacted by the service layer and rollback logs are shown on failure.') }}</div>

    @if (! is_array($operation))
        <div class="adm-row" style="margin-top: 12px;">
            <button type="button" class="adm-btn adm-btn-primary" wire:click="refreshOperation" wire:loading.attr="disabled" @disabled(! $canRead)>{{ __('Refresh Progress') }}</button>
        </div>
    @else
        @php
            $opStatus = is_string($operation['status'] ?? null) ? $operation['status'] : '';
            $steps = is_array($operation['steps'] ?? null) ? $operation['steps'] : [];
            $rollbackLog = is_array($operation['rollback_log'] ?? null) ? $operation['rollback_log'] : [];
            $rollbackPlan = is_array($operation['rollback_plan'] ?? null) ? $operation['rollback_plan'] : [];
            $inProgress = in_array($opStatus, ['pending', 'running'], true);
        @endphp

        <div class="adm-row" style="margin-top: 12px;" @if ($inProgress) wire:poll.3s="refreshOperation" @endif>
            <span class="adm-badge {{ $opStatus === 'succeeded' ? 'adm-badge-ok' : ($opStatus === 'failed' ? 'adm-badge-err' : 'adm-badge-warn') }}">{{ $opStatus }}</span>
            <span class="adm-badge adm-badge-muted">{{ __('Operation #') }}{{ $operation['id'] ?? 0 }}</span>
            <span class="adm-badge">{{ $operation['op_type'] ?? '' }}</span>
            @if ($inProgress)
                <span class="adm-hint" style="margin: 0;">{{ __('Jobs running, auto-refreshing...') }}</span>
            @endif
        </div>

        @if (! empty($operation['error_message']))
            <div class="adm-flash-err" style="margin-top: 10px;">{{ $operation['error_message'] }}</div>
        @endif

        <div class="adm-grid" style="margin-top: 12px;">
            <div><div class="adm-muted">{{ __('Tenant ID') }}</div><div>{{ $operation['tenant_id'] ?? '-' }}</div></div>
            <div><div class="adm-muted">{{ __('Target Pack') }}</div><div>{{ $operation['to_pack_id'] ?? '-' }} v{{ $operation['to_version'] ?? '-' }}</div></div>
            <div><div class="adm-muted">{{ __('Requester / Operator') }}</div><div>{{ $operation['requested_by'] ?? '-' }} / {{ $operation['executed_by'] ?? '-' }}</div></div>
            <div><div class="adm-muted">{{ __('Idempotency Key') }}</div><div class="adm-code">{{ $operation['idempotency_key'] ?? '-' }}</div></div>
            <div><div class="adm-muted">{{ __('Created At') }}</div><div>{{ $operation['created_at'] ?? '-' }}</div></div>
            <div><div class="adm-muted">{{ __('Start / End') }}</div><div>{{ $operation['started_at'] ?? '-' }} / {{ $operation['finished_at'] ?? '-' }}</div></div>
            <div><div class="adm-muted">{{ __('Rollback Point') }}</div><div class="adm-code">{{ $operation['rollback_point'] ?? '-' }}</div></div>
            <div><div class="adm-muted">{{ __('Replay Confirmation') }}</div><div>{{ $replayed ? __('Yes (idempotent replay)') : __('No') }}</div></div>
        </div>

        <h4 class="adm-section-title" style="margin-top: 14px;">{{ __('Step Logs (') }}{{ count($steps) }})</h4>
        @if ($steps === [])
            <div class="adm-muted">{{ __('No step logs') }}</div>
        @else
            <div class="adm-table-wrap">
                <table class="adm-table">
                    <thead><tr><th>{{ __('Step') }}</th><th>{{ __('Status') }}</th><th>{{ __('Time') }}</th><th>{{ __('Details') }}</th></tr></thead>
                    <tbody>
                        @foreach ($steps as $entry)
                            @php $entry = is_array($entry) ? $entry : []; @endphp
                            <tr>
                                <td class="adm-code">{{ $entry['step'] ?? '' }}</td>
                                <td>{{ $entry['status'] ?? $entry['result'] ?? '' }}</td>
                                <td>{{ $entry['at'] ?? $entry['timestamp'] ?? '' }}</td>
                                <td class="adm-code">{{ isset($entry['detail']) ? (is_scalar($entry['detail']) ? $entry['detail'] : json_encode($entry['detail'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) : '-' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <h4 class="adm-section-title" style="margin-top: 14px;">{{ __('Rollback Plan & Logs') }}</h4>
        <div class="adm-hint" style="margin-top: 4px;">{{ __('Rollback Plan: ') }}{{ $rollbackPlan !== [] ? implode(', ', array_map(static fn ($item) => is_scalar($item) ? (string) $item : json_encode($item, JSON_UNESCAPED_UNICODE), $rollbackPlan)) : __('None') }}</div>
        @if ($rollbackLog !== [])
            <div class="adm-flash-err" style="margin-top: 8px;">
                @foreach ($rollbackLog as $entry)
                    <div class="adm-code">{{ is_array($entry) ? json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $entry }}</div>
                @endforeach
            </div>
        @else
            <div class="adm-hint">{{ __('No rollback logs') }}</div>
        @endif

        <div class="adm-row" style="margin-top: 14px;">
            <button type="button" class="adm-btn" wire:click="refreshOperation" wire:loading.attr="disabled" @disabled(! $canRead)>{{ __('Refresh Progress') }}</button>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="goToHealth" wire:loading.attr="disabled" @disabled(! $canRead)>
                {{ __('Next: Health check (step 8)') }}
            </button>
        </div>
    @endif
</div>
