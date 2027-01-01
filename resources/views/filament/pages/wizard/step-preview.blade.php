<div class="adm-card">
    <h3 class="adm-section-title">{{ __('Step 3 · Installation Preview') }}</h3>
    <div class="adm-hint" style="margin-top: 0;">{{ __('Preview validates DDL in a temporary schema through PackInstaller without persistent side effects; audited as pack.preview.') }}</div>

    @if (! is_array($preview))
        <div class="adm-row" style="margin-top: 12px;">
            <button type="button" class="adm-btn adm-btn-primary" wire:click="runPreview" wire:loading.attr="disabled" @disabled(! $canRead)>
                {{ __('Generate Preview Report') }}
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
            <span class="adm-badge {{ $compatible ? 'adm-badge-ok' : 'adm-badge-err' }}">{{ $compatible ? __('Compatible') : __('Conflicts') }}</span>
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
            <div><div class="adm-muted">{{ __('Target Schema') }}</div><div class="adm-code">{{ $ddl['schema'] ?? '-' }}</div></div>
            <div><div class="adm-muted">{{ __('Estimated Duration') }}</div><div>{{ $ddl['estimated_duration_ms'] ?? 0 }} ms</div></div>
            <div><div class="adm-muted">{{ __('Resources') }}</div><div>{{ __('Role') }} {{ $resources['roles'] ?? 0 }} {{ __('/ Forms') }} {{ $resources['forms'] ?? 0 }} {{ __('/ Automations') }} {{ $resources['automations'] ?? 0 }} / Agent {{ $resources['agents'] ?? 0 }} {{ __('/ Dashboard') }} {{ $resources['dashboards'] ?? 0 }} {{ __('/ Dictionary') }} {{ $resources['dictionaries'] ?? 0 }} {{ __('/ Seed') }} {{ $resources['seed_rows'] ?? 0 }}</div></div>
            <div><div class="adm-muted">{{ __('Default Parameters') }}</div><div>{{ __('Timezone') }} {{ $defaults['timezone'] ?? '-' }} {{ __('/ Attachments') }} {{ $defaults['attachment_max_mb'] ?? '-' }} {{ __('MB / scan interval') }} {{ $defaults['scan_interval_min'] ?? '-' }} {{ __('minutes') }}</div></div>
        </div>

        <h4 class="adm-section-title" style="margin-top: 14px;">{{ __('DDL Tables (') }}{{ count($tables) }})</h4>
        <div class="adm-table-wrap">
            <table class="adm-table">
                <thead><tr><th>{{ __('Table Name') }}</th><th>{{ __('Columns') }}</th><th>{{ __('Indexes') }}</th><th>{{ __('Unique Constraints') }}</th></tr></thead>
                <tbody>
                    @forelse ($tables as $table)
                        <tr>
                            <td>{{ $table['name'] ?? '' }}</td>
                            <td>{{ $table['columns'] ?? 0 }}</td>
                            <td>{{ $table['indexes'] ?? 0 }}</td>
                            <td>{{ $table['unique'] ?? 0 }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4">{{ __('No DDL tables') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <h4 class="adm-section-title" style="margin-top: 14px;">{{ __('Rollback Plan') }}</h4>
        <ul style="margin: 6px 0 0; padding-left: 18px; font-size: 13px;">
            @forelse ($rollbacks as $item)
                <li class="adm-code">{{ is_scalar($item) ? $item : json_encode($item, JSON_UNESCAPED_UNICODE) }}</li>
            @empty
                <li class="adm-muted">{{ __('None') }}</li>
            @endforelse
        </ul>

        <div class="adm-row" style="margin-top: 14px;">
            <button type="button" class="adm-btn" wire:click="runPreview" wire:loading.attr="disabled" @disabled(! $canRead)>{{ __('Re-preview') }}</button>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="goToParams" wire:loading.attr="disabled" @disabled(! $compatible)>
                {{ __('Next: Configure pack parameters (step 4)') }}
            </button>
        </div>
    @endif
</div>
