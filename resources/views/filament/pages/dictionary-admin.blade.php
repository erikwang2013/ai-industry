<x-filament-panels::page>
    <div class="adm-stack">
        @if ($notice)
            <div class="adm-flash-ok">{{ $notice }}</div>
        @endif
        @if ($errorMessage)
            <div class="adm-flash-err">{{ $errorMessage }}</div>
        @endif

        <div class="adm-card">
            <div class="adm-toolbar">
                <div class="adm-field" style="flex: 1 1 240px;">
                    <label class="adm-label" for="adm-dict-code">{{ __('Dictionary Code') }}</label>
                    <input id="adm-dict-code" class="adm-input" type="text" wire:model.live.debounce.300ms="dictCode" placeholder="{{ __('e.g. mold_status') }}">
                </div>
                <label class="adm-check" style="margin-bottom: 4px;">
                    <input type="checkbox" wire:model.live="includeDisabled">
                    {{ __('Include Disabled Items') }}
                </label>
            </div>
            <div class="adm-hint">{{ __('Dictionary items from base/pack cannot be deleted, only disabled; referenced items cannot be deleted either.') }}</div>
        </div>

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">{{ __('Dictionary Items (') }}{{ count($items) }})</h2>
                @if (trim($dictCode) !== '')
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="newItem">{{ __('New Dictionary Item') }}</button>
                @endif
            </div>

            @if (trim($dictCode) === '')
                <div class="adm-empty">{{ __('Enter a dictionary code to view its items.') }}</div>
            @elseif ($items === [])
                <div class="adm-empty">{{ __('This dictionary has no items yet.') }}</div>
            @else
                <div class="adm-table-wrap" style="margin-top: 12px;">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>{{ __('Item Code') }}</th>
                                <th>{{ __('Display Name') }}</th>
                                <th>{{ __('Sort') }}</th>
                                <th>{{ __('Status') }}</th>
                                <th>{{ __('Source') }}</th>
                                <th>{{ __('Industry Pack') }}</th>
                                <th>{{ __('References') }}</th>
                                <th>{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($items as $item)
                                <tr wire:key="dict-item-{{ $item['id'] }}">
                                    <td><span class="adm-code">{{ $item['item_code'] }}</span></td>
                                    <td>{{ $item['item_label'] }}</td>
                                    <td>{{ $item['sort'] }}</td>
                                    <td>
                                        <span class="adm-badge {{ $item['status'] === 'enabled' ? 'adm-badge-ok' : 'adm-badge-muted' }}">{{ $item['status'] }}</span>
                                    </td>
                                    <td>{{ $item['source'] }}</td>
                                    <td>{{ $item['pack_id'] ?? '-' }}</td>
                                    <td>{{ $item['referenced_count'] }}</td>
                                    <td>
                                        <div class="adm-row">
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="editItem('{{ $item['item_code'] }}')">{{ __('Edit') }}</button>
                                            @if ($item['status'] === 'enabled')
                                                <button type="button" class="adm-btn adm-btn-sm" wire:click="disableItem('{{ $item['item_code'] }}')" wire:loading.attr="disabled" @disabled(! $canWrite)>{{ __('Disabled') }}</button>
                                            @endif
                                            <button type="button" class="adm-btn adm-btn-sm adm-btn-danger" wire:confirm="{{ __('Delete this dictionary item?') }}" wire:click="deleteItem('{{ $item['item_code'] }}')" wire:loading.attr="disabled" @disabled(! $canWrite)>{{ __('Delete') }}</button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div class="adm-card">
            <h2 class="adm-section-title">{{ $editingExisting ? __('Edit Dictionary Item: ').$originalCode : __('New Dictionary Item') }}</h2>
            <div class="adm-grid">
                <div class="adm-field">
                    <label class="adm-label" for="adm-dict-item-code">{{ __('Item Code') }}</label>
                    <input id="adm-dict-item-code" class="adm-input" type="text" wire:model="editItemCode" @disabled($editingExisting) placeholder="{{ __('e.g. designing') }}">
                    <div class="adm-hint">{{ __('1..64 characters: letters, digits, . _ -; must start with a letter or digit.') }}</div>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-dict-item-label">{{ __('Display Name') }}</label>
                    <input id="adm-dict-item-label" class="adm-input" type="text" wire:model="editItemLabel" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-dict-item-sort">{{ __('Sort') }}</label>
                    <input id="adm-dict-item-sort" class="adm-input" type="text" wire:model="editSort" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-dict-item-status">{{ __('Status') }}</label>
                    <select id="adm-dict-item-status" class="adm-select" wire:model="editStatus" @disabled(! $canWrite)>
                        <option value="enabled">enabled</option>
                        <option value="disabled">disabled</option>
                    </select>
                </div>
            </div>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="saveItem" wire:loading.attr="disabled" @disabled(! $canWrite || trim($dictCode) === '')>{{ __('Save Dictionary Item') }}</button>
        </div>
    </div>
</x-filament-panels::page>
