<div class="adm-card">
    <h3 class="adm-section-title">{{ __('Step 8 · Health Check Report') }}</h3>
    <div class="adm-hint" style="margin-top: 0;">{{ __('Read-only self-check of schemas, tables, columns, indexes, constraints, roles, definitions, dictionaries and configuration; audited as pack.health.') }}</div>

    @if (! is_array($health))
        <div class="adm-row" style="margin-top: 12px;">
            <button type="button" class="adm-btn adm-btn-primary" wire:click="runHealth" wire:loading.attr="disabled" @disabled(! $canRead)>{{ __('Run Health Check') }}</button>
        </div>
    @else
        @php
            $healthOk = ($health['ok'] ?? false) === true;
            $checks = is_array($health['checks'] ?? null) ? $health['checks'] : [];
            $healthErrors = is_array($health['errors'] ?? null) ? $health['errors'] : [];
        @endphp

        <div class="adm-row" style="margin-top: 12px;">
            <span class="adm-badge {{ $healthOk ? 'adm-badge-ok' : 'adm-badge-err' }}">{{ $healthOk ? __('Health check passed') : __('Health check failed') }}</span>
            <span class="adm-badge">{{ $health['pack_id'] ?? '-' }} v{{ $health['pack_version'] ?? '-' }}</span>
            <span class="adm-badge adm-badge-muted">binding: {{ $health['binding_status'] ?? '-' }}</span>
            <span class="adm-muted">{{ __('Checked at: ') }}{{ $health['checked_at'] ?? '-' }}</span>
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
                <thead><tr><th>{{ __('Check') }}</th><th>{{ __('Result') }}</th><th>{{ __('Details') }}</th></tr></thead>
                <tbody>
                    @forelse ($checks as $check)
                        @php $check = is_array($check) ? $check : []; @endphp
                        <tr>
                            <td class="adm-code">{{ $check['name'] ?? '' }}</td>
                            <td>
                                <span class="adm-badge {{ ($check['ok'] ?? false) ? 'adm-badge-ok' : 'adm-badge-err' }}">
                                    {{ ($check['ok'] ?? false) ? __('Passed') : __('Failed') }}
                                </span>
                            </td>
                            <td>{{ $check['detail'] ?? '-' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3">{{ __('No checks') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="adm-row" style="margin-top: 14px;">
            <button type="button" class="adm-btn" wire:click="runHealth" wire:loading.attr="disabled" @disabled(! $canRead)>{{ __('Recheck') }}</button>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="goToActivation" wire:loading.attr="disabled" @disabled(! $canRead)>
                {{ __('Next: Activate & report (step 9)') }}
            </button>
        </div>
    @endif
</div>
