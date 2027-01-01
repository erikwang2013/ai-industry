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
                <h2 class="adm-section-title" style="margin: 0;">{{ __('Partners (total') }} {{ $total }} {{ __(' items)') }}</h2>
                <div class="adm-row">
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="resetFilters">{{ __('Reset Filters') }}</button>
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="newPartner">{{ __('New Partner') }}</button>
                </div>
            </div>
            <div class="adm-toolbar" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-type">{{ __('Type') }}</label>
                    <select id="adm-partner-type" class="adm-select" wire:model.live="filterType">
                        <option value="">{{ __('All') }}</option>
                        <option value="supplier">supplier</option>
                        <option value="customer">customer</option>
                        <option value="partner">partner</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-status">{{ __('Status') }}</label>
                    <select id="adm-partner-status" class="adm-select" wire:model.live="filterStatus">
                        <option value="">{{ __('All') }}</option>
                        <option value="enabled">enabled</option>
                        <option value="disabled">disabled</option>
                    </select>
                </div>
                <div class="adm-field" style="flex: 1 1 220px;">
                    <label class="adm-label" for="adm-partner-q">{{ __('Keyword') }}</label>
                    <input id="adm-partner-q" class="adm-input" type="search" wire:model.live.debounce.300ms="filterQ" placeholder="{{ __('Code / Name / Contact') }}">
                </div>
            </div>
        </div>

        <div class="adm-card">
            @if ($rows === [])
                <div class="adm-empty">{{ __('No partners.') }}</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>{{ __('Code') }}</th>
                                <th>{{ __('Type') }}</th>
                                <th>{{ __('Name') }}</th>
                                <th>{{ __('Category') }}</th>
                                <th>{{ __('Contact') }}</th>
                                <th>{{ __('Phone') }}</th>
                                <th>{{ __('Email') }}</th>
                                <th>{{ __('Status') }}</th>
                                <th>{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="partner-{{ $row['id'] }}">
                                    <td><span class="adm-code">{{ $row['code'] ?? '' }}</span></td>
                                    <td>{{ $row['type'] ?? '' }}</td>
                                    <td>{{ $row['name'] ?? '' }}</td>
                                    <td>{{ $row['category'] ?? '-' }}</td>
                                    <td>{{ $row['contact_name'] ?? '-' }}</td>
                                    <td>{{ $row['contact_phone'] ?? '-' }}</td>
                                    <td>{{ $row['contact_email'] ?? '-' }}</td>
                                    <td>
                                        <span class="adm-badge {{ ($row['status'] ?? '') === 'enabled' ? 'adm-badge-ok' : 'adm-badge-muted' }}">{{ $row['status'] ?? '' }}</span>
                                    </td>
                                    <td>
                                        <div class="adm-row">
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="edit({{ $row['id'] }})">{{ __('Edit') }}</button>
                                            @if (($row['status'] ?? '') === 'enabled')
                                                <button type="button" class="adm-btn adm-btn-sm" wire:click="toggleStatus({{ $row['id'] }}, 'disabled')" wire:loading.attr="disabled" @disabled(! $canWrite)>{{ __('Disabled') }}</button>
                                            @else
                                                <button type="button" class="adm-btn adm-btn-sm" wire:click="toggleStatus({{ $row['id'] }}, 'enabled')" wire:loading.attr="disabled" @disabled(! $canWrite)>{{ __('Enabled') }}</button>
                                            @endif
                                            <button type="button" class="adm-btn adm-btn-sm adm-btn-danger" wire:confirm="{{ __('Delete this partner?') }}" wire:click="delete({{ $row['id'] }})" wire:loading.attr="disabled" @disabled(! $canWrite)>{{ __('Delete') }}</button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="adm-row adm-between" style="margin-top: 12px;">
                    <span class="adm-muted">{{ __('Page') }} {{ $page }} / {{ $totalPages }} {{ __('page') }}</span>
                    <div class="adm-row">
                        <button type="button" class="adm-btn adm-btn-sm" wire:click="goPage({{ $page - 1 }})" @disabled($page <= 1)>{{ __('Previous') }}</button>
                        <button type="button" class="adm-btn adm-btn-sm" wire:click="goPage({{ $page + 1 }})" @disabled($page >= $totalPages)>{{ __('Next') }}</button>
                    </div>
                </div>
            @endif
        </div>

        <div class="adm-card">
            <h2 class="adm-section-title">{{ $editingId > 0 ? __('Edit Partner') : __('New Partner') }}</h2>
            <div class="adm-grid">
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-code">{{ __('Code (immutable after creation)') }}</label>
                    <input id="adm-partner-code" class="adm-input" type="text" wire:model="formCode" @disabled($editingId > 0) placeholder="{{ __('e.g. SUP001') }}">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-form-type">{{ __('Type') }}</label>
                    <select id="adm-partner-form-type" class="adm-select" wire:model="formType" @disabled(! $canWrite)>
                        <option value="supplier">supplier</option>
                        <option value="customer">customer</option>
                        <option value="partner">partner</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-name">{{ __('Name') }}</label>
                    <input id="adm-partner-name" class="adm-input" type="text" wire:model="formName" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-category">{{ __('Category (optional)') }}</label>
                    <input id="adm-partner-category" class="adm-input" type="text" wire:model="formCategory" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-contact">{{ __('Contact (optional)') }}</label>
                    <input id="adm-partner-contact" class="adm-input" type="text" wire:model="formContactName" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-phone">{{ __('Phone (optional)') }}</label>
                    <input id="adm-partner-phone" class="adm-input" type="text" wire:model="formContactPhone" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-email">{{ __('Email (optional)') }}</label>
                    <input id="adm-partner-email" class="adm-input" type="text" wire:model="formContactEmail" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-form-status">{{ __('Status') }}</label>
                    <select id="adm-partner-form-status" class="adm-select" wire:model="formStatus" @disabled(! $canWrite)>
                        <option value="enabled">enabled</option>
                        <option value="disabled">disabled</option>
                    </select>
                </div>
            </div>
            <div class="adm-hint">{{ __('Phone/email fields in lists and prefill follow field masking rules; keep the masked value unchanged to preserve the original, or re-enter to overwrite.') }}</div>
            <button type="button" class="adm-btn adm-btn-primary" style="margin-top: 10px;" wire:click="save" wire:loading.attr="disabled" @disabled(! $canWrite)>{{ __('Save Partner') }}</button>
        </div>
    </div>
</x-filament-panels::page>
