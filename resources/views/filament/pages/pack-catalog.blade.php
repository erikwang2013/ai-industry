<x-filament-panels::page>
    <div class="adm-stack">
        @if ($error)
            <div class="adm-flash-err">{{ $error }}</div>
        @endif

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">{{ __('Published Industry Packs (total') }} {{ count($packs) }} {{ __(' items)') }}</h2>
                <a class="adm-btn adm-btn-primary" href="{{ \App\Filament\Pages\TenantWizard::getUrl() }}">{{ __('New Tenant Wizard') }}</a>
            </div>

            @if ($packs === [])
                <div class="adm-empty">{{ __('No published industry packs.') }}</div>
            @else
                <div class="adm-table-wrap" style="margin-top: 12px;">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>{{ __('Pack Code') }}</th>
                                <th>{{ __('Name') }}</th>
                                <th>{{ __('Version') }}</th>
                                <th>{{ __('Status') }}</th>
                                <th>{{ __('Main Entity') }}</th>
                                <th>{{ __('Initial State') }}</th>
                                <th>{{ __('Resource Stats') }}</th>
                                <th>{{ __('Summary') }}</th>
                                <th>{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($packs as $pack)
                                @php
                                    $counts = is_array($pack['resources'] ?? null) ? $pack['resources'] : [];
                                    $process = is_array($pack['process'] ?? null) ? $pack['process'] : [];
                                @endphp
                                <tr wire:key="pack-{{ $pack['pack_id'] }}-{{ $pack['version'] }}">
                                    <td><strong>{{ $pack['pack_id'] }}</strong></td>
                                    <td>{{ $pack['name'] ?? '' }}</td>
                                    <td>{{ $pack['version'] ?? '' }}</td>
                                    <td><span class="adm-badge adm-badge-ok">{{ $pack['status'] ?? '' }}</span></td>
                                    <td>{{ $pack['main_entity'] ?? '-' }}</td>
                                    <td>{{ $process['initial'] ?? '-' }}</td>
                                    <td>
                                        {{ __('Table') }} {{ $counts['tables'] ?? 0 }} {{ __('· Roles') }} {{ $counts['roles'] ?? 0 }}
                                        {{ __('· Forms') }} {{ $counts['forms'] ?? 0 }} {{ __('· Automations') }} {{ $counts['automations'] ?? 0 }}
                                        · Agent {{ $counts['agents'] ?? 0 }} {{ __('· Dashboards') }} {{ $counts['dashboards'] ?? 0 }}
                                        {{ __('· Dictionaries') }} {{ $counts['dictionaries'] ?? 0 }}
                                    </td>
                                    <td>{{ $pack['description'] ?? '' }}</td>
                                    <td>
                                        <button
                                            type="button"
                                            class="adm-btn adm-btn-sm"
                                            wire:click="showPack('{{ $pack['pack_id'] }}', '{{ $pack['version'] ?? '' }}')"
                                        >{{ __('View Manifest') }}</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        @if (is_array($detail))
            @php
                $packProcess = is_array($detail['process'] ?? null) ? $detail['process'] : [];
                $states = is_array($packProcess['states'] ?? null) ? $packProcess['states'] : [];
                $transitions = is_array($packProcess['transitions'] ?? null) ? $packProcess['transitions'] : [];
                $resources = is_array($detail['resources'] ?? null) ? $detail['resources'] : [];
                $packDetail = is_array($detail['detail'] ?? null) ? $detail['detail'] : [];
                $entities = is_array($packDetail['entities'] ?? null) ? $packDetail['entities'] : [];
                $sections = [
                    'roles' => __('Role'),
                    'forms' => __('Forms'),
                    'automations' => __('Automations'),
                    'agents' => 'Agent',
                    'dashboards' => __('Dashboards'),
                    'dictionaries' => __('Dictionary'),
                    'coding_rules' => __('Coding Rules'),
                ];
            @endphp
            <div class="adm-card">
                <div class="adm-row adm-between">
                    <div class="adm-row">
                        <h2 class="adm-section-title" style="margin: 0;">{{ __('Manifest Details: ') }}{{ $detail['pack_id'] }} v{{ $detail['version'] }}</h2>
                        <span class="adm-badge">{{ $detail['name'] ?? '' }}</span>
                    </div>
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="clearPack">{{ __('Close') }}</button>
                </div>

                <div class="adm-grid" style="margin-top: 12px;">
                    <div><div class="adm-muted">{{ __('Description') }}</div><div>{{ $detail['description'] ?? '' }}</div></div>
                    <div><div class="adm-muted">{{ __('Main Object') }}</div><div>{{ $detail['main_entity'] ?? '-' }} / {{ $detail['main_table'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Core Version Requirement') }}</div><div>{{ $detail['core_version_range'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Schema compatibility') }}</div><div>{{ is_array($detail['schema_compat'] ?? null) ? implode(', ', array_map('strval', $detail['schema_compat'])) : '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Manifest Checksum') }}</div><div class="adm-code">{{ $detail['manifest_checksum'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Capabilities') }}</div><div>{{ is_array($detail['capabilities_required'] ?? null) && $detail['capabilities_required'] !== [] ? implode(', ', array_map('strval', $detail['capabilities_required'])) : '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Published At') }}</div><div>{{ $detail['published_at'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Resource Stats') }}</div><div>{{ __('Table') }} {{ $resources['tables'] ?? 0 }} {{ __('/ Roles') }} {{ $resources['roles'] ?? 0 }} {{ __('/ Forms') }} {{ $resources['forms'] ?? 0 }} {{ __('/ Automations') }} {{ $resources['automations'] ?? 0 }} / Agent {{ $resources['agents'] ?? 0 }} {{ __('/ Dashboard') }} {{ $resources['dashboards'] ?? 0 }} {{ __('/ Dictionary') }} {{ $resources['dictionaries'] ?? 0 }}</div></div>
                </div>

                <h3 class="adm-section-title" style="margin-top: 16px;">{{ __('Entity') }}</h3>
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead><tr><th>key</th><th>{{ __('Table Name') }}</th><th>{{ __('Code') }}</th><th>{{ __('Fields') }}</th></tr></thead>
                        <tbody>
                            @forelse ($entities as $entity)
                                <tr>
                                    <td>{{ $entity['key'] ?? '' }}</td>
                                    <td>{{ $entity['table'] ?? '' }}</td>
                                    <td>{{ $entity['code'] ?? '-' }}</td>
                                    <td>{{ $entity['fields'] ?? 0 }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4">{{ __('No entity definitions') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <h3 class="adm-section-title" style="margin-top: 16px;">{{ __('Process Status') }}</h3>
                <div class="adm-row" style="margin-bottom: 8px;">
                    @foreach ($states as $state)
                        <span class="adm-badge {{ ($state['is_terminal'] ?? false) ? 'adm-badge-muted' : '' }}">
                            {{ $state['code'] ?? '' }} {{ $state['label'] ?? '' }}{{ ($state['is_terminal'] ?? false) ? __(' (terminal)') : '' }}
                        </span>
                    @endforeach
                </div>
                @if ($transitions !== [])
                    <div class="adm-hint" style="margin-top: 0;">
                        @foreach ($transitions as $transition)
                            <span class="adm-code">{{ $transition['code'] ?? '' }}: {{ implode(',', is_array($transition['from'] ?? null) ? array_map('strval', $transition['from']) : []) }} → {{ $transition['to'] ?? '' }}</span>@if (! $loop->last) &nbsp;|&nbsp; @endif
                        @endforeach
                    </div>
                @endif

                <div class="adm-grid" style="margin-top: 16px;">
                    @foreach ($sections as $key => $label)
                        @php $items = is_array($packDetail[$key] ?? null) ? $packDetail[$key] : []; @endphp
                        <div>
                            <h3 class="adm-section-title">{{ $label }}({{ count($items) }})</h3>
                            @forelse ($items as $item)
                                <div class="adm-hint" style="margin-top: 2px;">{{ $item['code'] ?? '' }} · {{ $item['name'] ?? '' }}</div>
                            @empty
                                <div class="adm-muted">{{ __('None') }}</div>
                            @endforelse
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
