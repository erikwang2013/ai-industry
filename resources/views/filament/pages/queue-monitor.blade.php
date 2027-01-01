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
                    {{ __('Queue & Job Monitor') }}
                    @if (is_array($overview) && isset($overview['status']))
                        <span class="adm-badge {{ ($overview['status'] ?? '') === 'ok' ? 'adm-badge-ok' : (($overview['status'] ?? '') === 'critical' ? 'adm-badge-err' : 'adm-badge-warn') }}">{{ strtoupper((string) $overview['status']) }}</span>
                    @endif
                </h2>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="refresh">{{ __('Refresh') }}</button>
            </div>
            <div class="adm-hint">{{ __('Driver') }} {{ $overview['driver'] ?? '-' }} {{ __('· Status') }} {{ $overview['status'] ?? '-' }} {{ __('· Threshold: backlog') }} {{ $overview['thresholds']['queue_backlog'] ?? '-' }} {{ __('/ Oldest wait') }} {{ $overview['thresholds']['queue_oldest_seconds'] ?? '-' }} {{ __('sec / 24h failures') }} {{ $overview['thresholds']['failed_jobs'] ?? '-' }}</div>
            @if (! ($overview['available'] ?? true))
                <div class="adm-empty">{{ __('Current queue driver is not database; queue backlog stats are skipped.') }}</div>
            @else
                <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
                    <div><div class="adm-muted">{{ __('Pending Jobs') }}</div><div><strong>{{ $overview['pending'] ?? 0 }}</strong></div></div>
                    <div><div class="adm-muted">{{ __('Oldest Wait (seconds)') }}</div><div><strong>{{ $overview['oldest_seconds'] ?? 0 }}</strong></div></div>
                    <div><div class="adm-muted">{{ __('Total Failed Jobs') }}</div><div><strong>{{ $overview['failed_total'] ?? 0 }}</strong></div></div>
                    <div><div class="adm-muted">{{ __('24h failures') }}</div><div><strong>{{ $overview['failed_24h'] ?? 0 }}</strong></div></div>
                    <div><div class="adm-muted">{{ __('7-day failures') }}</div><div><strong>{{ $overview['failed_7d'] ?? 0 }}</strong></div></div>
                </div>
            @endif
        </div>

        @if (($overview['queues'] ?? []) !== [])
            <div class="adm-card">
                <h2 class="adm-section-title">{{ __('Queue Backlog') }}</h2>
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>{{ __('Queue') }}</th>
                                <th>{{ __('Pending') }}</th>
                                <th>{{ __('Oldest Wait (seconds)') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($overview['queues'] as $queue)
                                <tr wire:key="queue-{{ $queue['queue'] }}">
                                    <td><span class="adm-code">{{ $queue['queue'] }}</span></td>
                                    <td>{{ $queue['pending'] }}</td>
                                    <td>{{ $queue['oldest_seconds'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">{{ __('Failed Jobs (') }}{{ count($failed) }} {{ __(' records)') }}</h2>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="resetFilters">{{ __('Reset Filters') }}</button>
            </div>
            <div class="adm-toolbar" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-queue-filter">{{ __('Queue') }}</label>
                    <select id="adm-queue-filter" class="adm-select" wire:model.live="filterQueue" wire:change="refresh">
                        <option value="">{{ __('All') }}</option>
                        @foreach ($failedQueues as $queueName)
                            <option value="{{ $queueName }}">{{ $queueName }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="adm-hint">{{ __('Only the latest 100 failed jobs are shown; retry uses') }} <code>queue:retry</code> {{ __('Re-queue and audit (') }}<code>queue.retry</code>{{ __(') without exposing raw payloads or stack traces.') }}</div>
            @if ($failed === [])
                <div class="adm-empty">{{ __('No failed jobs.') }}</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>{{ __('Failed At') }}</th>
                                <th>{{ __('Queue') }}</th>
                                <th>{{ __('Tasks') }}</th>
                                <th>{{ __('Error Summary') }}</th>
                                <th>{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($failed as $row)
                                <tr wire:key="failed-{{ $row['uuid'] }}">
                                    <td>{{ $row['failed_at'] }}</td>
                                    <td><span class="adm-code">{{ $row['queue'] }}</span></td>
                                    <td>{{ $row['job'] }}</td>
                                    <td>{{ $row['exception'] ?: '-' }}</td>
                                    <td>
                                        @if ($canRetry)
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="retryFailedJob('{{ $row['uuid'] }}')" wire:confirm="{{ __('Retry this failed job?') }}">{{ __('Retry') }}</button>
                                        @else
                                            <span class="adm-muted">{{ __('Read-only') }}</span>
                                        @endif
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
