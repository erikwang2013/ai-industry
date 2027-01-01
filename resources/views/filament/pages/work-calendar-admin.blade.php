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
                <h2 class="adm-section-title" style="margin: 0;">{{ __('Work Calendar (') }}{{ count($rows) }} {{ __(' records)') }}</h2>
                <div class="adm-row">
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="resetFilters">{{ __('Reset Filters') }}</button>
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="newEntry">{{ __('New Slot') }}</button>
                </div>
            </div>
            <div class="adm-toolbar" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-from">{{ __('Start Date') }}</label>
                    <input id="adm-wc-from" class="adm-input" type="date" wire:model.live="from">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-to">{{ __('End Date') }}</label>
                    <input id="adm-wc-to" class="adm-input" type="date" wire:model.live="to">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-dept">{{ __('Department ID') }}</label>
                    <input id="adm-wc-dept" class="adm-input" type="text" wire:model.live.debounce.300ms="filterDeptId" placeholder="{{ __('Optional') }}">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-equipment">{{ __('Device ID') }}</label>
                    <input id="adm-wc-equipment" class="adm-input" type="text" wire:model.live.debounce.300ms="filterEquipmentId" placeholder="{{ __('Optional') }}">
                </div>
            </div>
            <div class="adm-hint">{{ __('Saving the same (tenant, date, shift, department, equipment) slot overwrites it; unconfigured dates default to Monday-Friday working days.') }}</div>
        </div>

        <div class="adm-card">
            @if ($rows === [])
                <div class="adm-empty">{{ __('No work calendar entries.') }}</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>{{ __('Date') }}</th>
                                <th>{{ __('Workday') }}</th>
                                <th>{{ __('Shift') }}</th>
                                <th>{{ __('Start / End') }}</th>
                                <th>{{ __('Available Hours') }}</th>
                                <th>{{ __('Department / Equipment') }}</th>
                                <th>{{ __('Remark') }}</th>
                                <th>{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="wc-{{ $row['id'] }}">
                                    <td>{{ $row['date'] }}</td>
                                    <td>
                                        <span class="adm-badge {{ $row['is_workday'] ? 'adm-badge-ok' : 'adm-badge-muted' }}">{{ $row['is_workday'] ? __('Workday') : __('Day off') }}</span>
                                    </td>
                                    <td><span class="adm-code">{{ $row['shift_code'] }}</span></td>
                                    <td>{{ $row['start_time'] ?? '-' }} / {{ $row['end_time'] ?? '-' }}</td>
                                    <td>{{ $row['available_hours'] }}</td>
                                    <td>{{ $row['dept_id'] !== null ? __('Department ').$row['dept_id'] : '-' }} / {{ $row['equipment_id'] !== null ? __('Device ').$row['equipment_id'] : '-' }}</td>
                                    <td>{{ $row['note'] ?? '-' }}</td>
                                    <td>
                                        <div class="adm-row">
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="edit({{ $row['id'] }})">{{ __('Edit') }}</button>
                                            <button type="button" class="adm-btn adm-btn-sm adm-btn-danger" wire:confirm="{{ __('Delete this calendar slot?') }}" wire:click="delete({{ $row['id'] }})" wire:loading.attr="disabled" @disabled(! $canWrite)>{{ __('Delete') }}</button>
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
            <h2 class="adm-section-title">{{ $editingId > 0 ? __('Edit Calendar Slot (overwrites by slot key)') : __('Add/Update Calendar Slot') }}</h2>
            <div class="adm-grid">
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-date">{{ __('Date (YYYY-MM-DD)') }}</label>
                    <input id="adm-wc-date" class="adm-input" type="date" wire:model="date" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-shift">{{ __('Shift Code') }}</label>
                    <input id="adm-wc-shift" class="adm-input" type="text" wire:model="shiftCode" @disabled(! $canWrite) placeholder="day">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-start">{{ __('Start Time (HH:MM, optional)') }}</label>
                    <input id="adm-wc-start" class="adm-input" type="text" wire:model="startTime" @disabled(! $canWrite) placeholder="09:00">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-end">{{ __('End Time (HH:MM, optional)') }}</label>
                    <input id="adm-wc-end" class="adm-input" type="text" wire:model="endTime" @disabled(! $canWrite) placeholder="18:00">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-hours">{{ __('Available Hours (0..24)') }}</label>
                    <input id="adm-wc-hours" class="adm-input" type="text" wire:model="availableHours" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-form-dept">{{ __('Department ID (optional)') }}</label>
                    <input id="adm-wc-form-dept" class="adm-input" type="text" wire:model="formDeptId" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-form-equipment">{{ __('Device ID (optional)') }}</label>
                    <input id="adm-wc-form-equipment" class="adm-input" type="text" wire:model="formEquipmentId" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-note">{{ __('Remark (optional, max 255 chars)') }}</label>
                    <input id="adm-wc-note" class="adm-input" type="text" wire:model="note" @disabled(! $canWrite)>
                </div>
            </div>
            <div class="adm-row" style="margin-bottom: 12px;">
                <label class="adm-check">
                    <input type="checkbox" wire:model="isWorkday" @disabled(! $canWrite)>
                    {{ __('This slot is a workday') }}
                </label>
            </div>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="save" wire:loading.attr="disabled" @disabled(! $canWrite)>{{ __('Save Calendar Slot') }}</button>
        </div>
    </div>
</x-filament-panels::page>
