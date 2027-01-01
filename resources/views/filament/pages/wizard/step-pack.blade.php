<div class="adm-card">
    <h3 class="adm-section-title">{{ __('Step 2 · Select Industry Pack') }}</h3>
    <div class="adm-hint" style="margin-top: 0;">{{ __('List ordered by PackCatalogService (MOLD last). Select a pack to view its summary and generate an installation preview.') }}</div>

    @if ($packs === [])
        <div class="adm-empty">{{ __('No published industry packs.') }}</div>
    @else
        <div class="adm-table-wrap" style="margin-top: 12px;">
            <table class="adm-table">
                <thead>
                    <tr>
                        <th>{{ __('Select') }}</th>
                        <th>{{ __('Pack Code') }}</th>
                        <th>{{ __('Name') }}</th>
                        <th>{{ __('Version') }}</th>
                        <th>{{ __('Main Entity') }}</th>
                        <th>{{ __('Initial State') }}</th>
                        <th>{{ __('Resources') }}</th>
                        <th>{{ __('Description') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($packs as $pack)
                        @php
                            $counts = is_array($pack['resources'] ?? null) ? $pack['resources'] : [];
                            $process = is_array($pack['process'] ?? null) ? $pack['process'] : [];
                        @endphp
                        <tr wire:key="wz-pack-{{ $pack['pack_id'] }}-{{ $pack['version'] }}">
                            <td>
                                <button
                                    type="button"
                                    class="adm-btn adm-btn-sm {{ $packId === ($pack['pack_id'] ?? '') ? 'adm-btn-primary' : '' }}"
                                    wire:click="selectPack('{{ $pack['pack_id'] }}', '{{ $pack['version'] ?? '' }}')"
                                >{{ $packId === ($pack['pack_id'] ?? '') ? __('Selected') : __('Select') }}</button>
                            </td>
                            <td><strong>{{ $pack['pack_id'] }}</strong></td>
                            <td>{{ $pack['name'] ?? '' }}</td>
                            <td>{{ $pack['version'] ?? '' }}</td>
                            <td>{{ $pack['main_entity'] ?? '-' }}</td>
                            <td>{{ $process['initial'] ?? '-' }}</td>
                            <td>{{ __('Table') }} {{ $counts['tables'] ?? 0 }} {{ __('/ Roles') }} {{ $counts['roles'] ?? 0 }} {{ __('/ Forms') }} {{ $counts['forms'] ?? 0 }} {{ __('/ Automations') }} {{ $counts['automations'] ?? 0 }}</td>
                            <td>{{ $pack['description'] ?? '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if (is_array($packDetail))
        @php
            $detailPart = is_array($packDetail['detail'] ?? null) ? $packDetail['detail'] : [];
            $entities = is_array($detailPart['entities'] ?? null) ? $detailPart['entities'] : [];
            $packProcess = is_array($packDetail['process'] ?? null) ? $packDetail['process'] : [];
            $states = is_array($packProcess['states'] ?? null) ? $packProcess['states'] : [];
            $detailSections = ['roles' => __('Role'), 'forms' => __('Forms'), 'automations' => __('Automations'), 'agents' => 'Agent', 'dashboards' => __('Dashboards'), 'dictionaries' => __('Dictionary'), 'coding_rules' => __('Coding Rules')];
        @endphp
        <div class="adm-card" style="margin-top: 14px;">
            <div class="adm-row adm-between">
                <div class="adm-row">
                    <strong>{{ __('Manifest Summary: ') }}{{ $packDetail['pack_id'] ?? '' }} v{{ $packDetail['version'] ?? '' }}</strong>
                    <span class="adm-badge adm-badge-ok">{{ __('Compatible Core') }} {{ $packDetail['core_version_range'] ?? '-' }}</span>
                </div>
                <span class="adm-code">{{ $packDetail['manifest_checksum'] ?? '' }}</span>
            </div>
            <div class="adm-hint">{{ $packDetail['description'] ?? '' }}</div>

            <div class="adm-row" style="margin-top: 10px;">
                @foreach ($states as $state)
                    <span class="adm-badge {{ ($state['is_terminal'] ?? false) ? 'adm-badge-muted' : '' }}">
                        {{ $state['code'] ?? '' }} {{ $state['label'] ?? '' }}
                    </span>
                @endforeach
            </div>

            <div class="adm-grid" style="margin-top: 12px;">
                <div>
                    <div class="adm-label">{{ __('Entities (') }}{{ count($entities) }})</div>
                    @foreach ($entities as $entity)
                        <div class="adm-hint" style="margin-top: 2px;">{{ $entity['key'] ?? '' }} → {{ $entity['table'] ?? '' }}({{ $entity['fields'] ?? 0 }} {{ __(' fields)') }}</div>
                    @endforeach
                </div>
                @foreach ($detailSections as $key => $label)
                    @php $items = is_array($detailPart[$key] ?? null) ? $detailPart[$key] : []; @endphp
                    <div>
                        <div class="adm-label">{{ $label }}({{ count($items) }})</div>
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

    <div class="adm-row" style="margin-top: 14px;">
        <button type="button" class="adm-btn adm-btn-primary" wire:click="goToPreview" wire:loading.attr="disabled" @disabled($packId === '')>
            {{ __('Next: Generate preview report (step 3)') }}
        </button>
    </div>
</div>
