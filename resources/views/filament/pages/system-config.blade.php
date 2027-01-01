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
                <h2 class="adm-section-title" style="margin: 0;">{{ __('System Parameters (total') }} {{ $total }} {{ __(' records, at most the first 100)') }}</h2>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="resetFilters">{{ __('Reset Filters') }}</button>
            </div>
            <div class="adm-toolbar" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-cfg-prefix">{{ __('Key Prefix') }}</label>
                    <input id="adm-cfg-prefix" class="adm-input" type="text" wire:model.live.debounce.300ms="prefix" placeholder="{{ __('e.g. threshold') }}">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-cfg-scope">{{ __('Scope') }}</label>
                    <select id="adm-cfg-scope" class="adm-select" wire:model.live="scope">
                        <option value="">{{ __('All') }}</option>
                        <option value="tenant">tenant</option>
                        <option value="pack">pack</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-cfg-pack">{{ __('Industry Pack') }}</label>
                    <input id="adm-cfg-pack" class="adm-input" type="text" wire:model.live.debounce.300ms="packId" placeholder="pack_id">
                </div>
            </div>

            @if ($rows === [])
                <div class="adm-empty">{{ __('No matching system parameters.') }}</div>
            @else
                <div class="adm-table-wrap" style="margin-top: 12px;">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>{{ __('Parameter Key') }}</th>
                                <th>{{ __('Scope / Pack') }}</th>
                                <th>{{ __('Value (masked)') }}</th>
                                <th>{{ __('Version') }}</th>
                                <th>{{ __('Description') }}</th>
                                <th>{{ __('Effective At') }}</th>
                                <th>{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="cfg-{{ $row['id'] }}">
                                    <td><span class="adm-code">{{ $row['key'] }}</span></td>
                                    <td>{{ $row['scope'] }}{{ $row['pack_id'] ? ' / '.$row['pack_id'] : '' }}</td>
                                    <td style="max-width: 320px; word-break: break-word;">{{ $row['value'] }}</td>
                                    <td>v{{ $row['version'] }}</td>
                                    <td>{{ $row['description'] ?? '-' }}</td>
                                    <td>{{ $row['effective_at'] ?? '-' }}</td>
                                    <td>
                                        @if ($row['is_llm'])
                                            <span class="adm-badge adm-badge-muted">{{ __('LLM Config (read-only)') }}</span>
                                        @else
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="selectRow({{ $row['id'] }})">{{ __('Edit') }}</button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">{{ $editingId !== null ? __('Edit System Parameter') : __('New System Parameter') }}</h2>
                @if ($editingId !== null)
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="newConfig">{{ __('Switch to New') }}</button>
                @endif
            </div>

            <div class="adm-grid" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-cfg-key">{{ __('Parameter Key') }}</label>
                    <input id="adm-cfg-key" class="adm-input" type="text" wire:model="editKey" @disabled($editingId !== null) placeholder="threshold.purchase_remind_days">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-cfg-edit-scope">{{ __('Scope') }}</label>
                    <select id="adm-cfg-edit-scope" class="adm-select" wire:model="editScope" @disabled($editingId !== null || ! $canWrite)>
                        <option value="tenant">tenant</option>
                        <option value="pack">pack</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-cfg-edit-pack">{{ __('Industry Pack (required for pack scope)') }}</label>
                    <input id="adm-cfg-edit-pack" class="adm-input" type="text" wire:model="editPackId" @disabled($editingId !== null || ! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-cfg-edit-effective">{{ __('Effective At (optional, Y-m-d H:i:s)') }}</label>
                    <input id="adm-cfg-edit-effective" class="adm-input" type="text" wire:model="editEffectiveAt" @disabled(! $canWrite) placeholder="{{ __('Leave blank to take effect immediately') }}">
                </div>
            </div>
            <div class="adm-field">
                <label class="adm-label" for="adm-cfg-value">{{ __('Parameter Value (JSON)') }}</label>
                <textarea id="adm-cfg-value" class="adm-textarea adm-code" wire:model="editValue" @disabled(! $canWrite) placeholder='{{ __('e.g. 15 or {"prefix":"M","sequence_length":4}') }}'></textarea>
                <div class="adm-hint">{{ __('Sensitive fields are replaced with [REDACTED] on prefill; enter the complete new value before saving. Manage llm.* keys through the LLM configuration API.') }}</div>
            </div>
            <div class="adm-field">
                <label class="adm-label" for="adm-cfg-desc">{{ __('Description (optional)') }}</label>
                <input id="adm-cfg-desc" class="adm-input" type="text" wire:model="editDescription" @disabled(! $canWrite)>
            </div>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="save" wire:loading.attr="disabled" @disabled(! $canWrite)>{{ __('Save Parameters') }}</button>
        </div>

        <div class="adm-card">
            <h2 class="adm-section-title">{{ __('LLM Configuration (read-only, managed via the LLM configuration API)') }}</h2>
            @if (! is_array($llm))
                <div class="adm-muted">{{ __('Unable to read LLM configuration summary.') }}</div>
            @else
                <div class="adm-grid">
                    <div><div class="adm-muted">{{ __('Default Provider') }}</div><div>{{ $llm['default_provider'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Timeout (seconds)') }}</div><div>{{ $llm['defaults']['timeout_seconds'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Max Tokens') }}</div><div>{{ $llm['defaults']['max_tokens'] ?? '-' }}</div></div>
                </div>
                @php $providers = is_array($llm['providers'] ?? null) ? $llm['providers'] : []; @endphp
                @if ($providers === [])
                    <div class="adm-hint">{{ __('No tenant-level LLM provider is configured yet.') }}</div>
                @else
                    <div class="adm-table-wrap" style="margin-top: 10px;">
                        <table class="adm-table">
                            <thead><tr><th>Provider</th><th>{{ __('Protocol') }}</th><th>Base URL</th><th>{{ __('Model') }}</th><th>{{ __('Enabled') }}</th><th>API Key</th></tr></thead>
                            <tbody>
                                @foreach ($providers as $id => $provider)
                                    <tr>
                                        <td><span class="adm-code">{{ $id }}</span>@if ($provider['is_custom'] ?? false) <span class="adm-badge adm-badge-muted">{{ __('Custom') }}</span>@endif</td>
                                        <td>{{ $provider['protocol'] ?? '-' }}</td>
                                        <td>{{ $provider['base_url'] ?? '-' }}</td>
                                        <td>{{ $provider['model'] ?? '-' }}</td>
                                        <td>{{ ($provider['enabled'] ?? false) ? __('Yes') : __('No') }}</td>
                                        <td>{{ ($provider['has_api_key'] ?? false) ? ($provider['api_key_masked'] ?? '****') : __('Not configured') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <div class="adm-hint">{{ __('Use PUT /api/v1/admin/llm/config to update LLM configuration (secrets are never shown in plain text in the admin panel).') }}</div>
            @endif
        </div>
    </div>
</x-filament-panels::page>
