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
                <h2 class="adm-section-title" style="margin: 0;">{{ __('Notification Templates (') }}{{ count($rows) }} {{ __(' records)') }}</h2>
                <div class="adm-row">
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="resetFilters">{{ __('Reset Filters') }}</button>
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="newTemplate">{{ __('New Template') }}</button>
                </div>
            </div>
            <div class="adm-toolbar" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-code">{{ __('Template Code') }}</label>
                    <input id="adm-tpl-code" class="adm-input" type="search" wire:model.live.debounce.300ms="filterCode">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-channel">{{ __('Channel') }}</label>
                    <select id="adm-tpl-channel" class="adm-select" wire:model.live="filterChannel">
                        <option value="">{{ __('All') }}</option>
                        @foreach ($channels as $channel)
                            <option value="{{ $channel }}">{{ $channel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-enabled">{{ __('Enabled') }}</label>
                    <select id="adm-tpl-enabled" class="adm-select" wire:model.live="filterEnabled">
                        <option value="">{{ __('All') }}</option>
                        <option value="1">{{ __('Enabled') }}</option>
                        <option value="0">{{ __('Disabled') }}</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-pack">{{ __('Industry Pack') }}</label>
                    <input id="adm-tpl-pack" class="adm-input" type="text" wire:model.live.debounce.300ms="filterPackId">
                </div>
            </div>
        </div>

        <div class="adm-card">
            @if ($rows === [])
                <div class="adm-empty">{{ __('No notification templates.') }}</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>{{ __('Template Code') }}</th>
                                <th>{{ __('Channel') }}</th>
                                <th>{{ __('Version') }}</th>
                                <th>{{ __('Title Template') }}</th>
                                <th>{{ __('Industry Pack') }}</th>
                                <th>{{ __('Status') }}</th>
                                <th>{{ __('Updated At') }}</th>
                                <th>{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="tpl-{{ $row['id'] }}">
                                    <td><span class="adm-code">{{ $row['template_code'] }}</span></td>
                                    <td>{{ $row['channel'] }}</td>
                                    <td>v{{ $row['version'] }}</td>
                                    <td>{{ $row['title_template'] }}</td>
                                    <td>{{ $row['pack_id'] ?? '-' }}</td>
                                    <td>
                                        <span class="adm-badge {{ $row['enabled'] ? 'adm-badge-ok' : 'adm-badge-muted' }}">{{ $row['enabled'] ? 'enabled' : 'disabled' }}</span>
                                    </td>
                                    <td>{{ $row['updated_at'] ?? '-' }}</td>
                                    <td>
                                        <div class="adm-row">
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="edit({{ $row['id'] }})">{{ __('Edit') }}</button>
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="toggle({{ $row['id'] }})" wire:loading.attr="disabled" @disabled(! $canWrite)>{{ $row['enabled'] ? __('Disabled') : __('Enabled') }}</button>
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="sendTest('{{ $row['template_code'] }}')" wire:loading.attr="disabled" @disabled(! $canWrite)>{{ __('Send Test') }}</button>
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
            <h2 class="adm-section-title">{{ $editingId > 0 ? __('Edit Notification Template (saving creates a new version)') : __('New Notification Template') }}</h2>
            <div class="adm-grid">
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-form-code">{{ __('Template Code') }}</label>
                    <input id="adm-tpl-form-code" class="adm-input" type="text" wire:model="formCode" @disabled($editingId > 0 || ! $canWrite) placeholder="{{ __('e.g. order.approved') }}">
                    @foreach ($formErrors['template_code'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-form-channel">{{ __('Channel') }}</label>
                    <select id="adm-tpl-form-channel" class="adm-select" wire:model="formChannel" @disabled($editingId > 0 || ! $canWrite)>
                        @foreach ($channels as $channel)
                            <option value="{{ $channel }}">{{ $channel }}</option>
                        @endforeach
                    </select>
                    @foreach ($formErrors['channel'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-form-pack">{{ __('Industry Pack (optional)') }}</label>
                    <input id="adm-tpl-form-pack" class="adm-input" type="text" wire:model="formPackId" @disabled(! $canWrite)>
                    @foreach ($formErrors['pack_id'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-form-enabled">{{ __('Enabled by Default') }}</label>
                    <label class="adm-check">
                        <input id="adm-tpl-form-enabled" type="checkbox" wire:model="formEnabled" @disabled(! $canWrite)>
                        enabled
                    </label>
                </div>
            </div>
            <div class="adm-field">
                <label class="adm-label" for="adm-tpl-form-title">{{ __('Title Template') }}</label>
                <input id="adm-tpl-form-title" class="adm-input" type="text" wire:model="formTitle" @disabled(! $canWrite) placeholder="{{ __('e.g. Approved: double-brace order_no') }}">
                @foreach ($formErrors['title_template'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
            </div>
            <div class="adm-field">
                <label class="adm-label" for="adm-tpl-form-body">{{ __('Body Template') }}</label>
                <textarea id="adm-tpl-form-body" class="adm-textarea" wire:model="formBody" @disabled(! $canWrite) placeholder="{{ __('Use double-brace variable placeholders') }}"></textarea>
                @foreach ($formErrors['body_template'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
            </div>
            <div class="adm-field">
                <label class="adm-label" for="adm-tpl-form-schema">{{ __('Variable Definitions (JSON object)') }}</label>
                <textarea id="adm-tpl-form-schema" class="adm-textarea adm-code" wire:model="formSchema" @disabled(! $canWrite) placeholder='{"order_no":{"type":"string","required":true}}'></textarea>
                @foreach ($formErrors['variables_schema'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
            </div>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="save" wire:loading.attr="disabled" @disabled(! $canWrite)>{{ __('Save Notification Template') }}</button>
        </div>

        <div class="adm-card">
            <h2 class="adm-section-title">{{ __('Send Test') }}</h2>
            <div class="adm-grid">
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-test-code">{{ __('Template Code') }}</label>
                    <input id="adm-tpl-test-code" class="adm-input" type="text" wire:model="testCode" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-test-channel">{{ __('Test Channel (inapp always included; non-inapp appended)') }}</label>
                    <select id="adm-tpl-test-channel" class="adm-select" wire:model="testChannel" @disabled(! $canWrite)>
                        @foreach ($channels as $channel)
                            <option value="{{ $channel }}">{{ $channel }}</option>
                        @endforeach
                    </select>
                    @foreach ($formErrors['channel'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
                </div>
            </div>
            <div class="adm-field">
                <label class="adm-label" for="adm-tpl-test-vars">{{ __('Test Variables (JSON object, optional)') }}</label>
                <textarea id="adm-tpl-test-vars" class="adm-textarea adm-code" wire:model="testVars" @disabled(! $canWrite) placeholder='{{ __('{"title":"Test Title"}') }}'></textarea>
                @foreach ($formErrors['vars'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
            </div>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="sendTest" wire:loading.attr="disabled" @disabled(! $canWrite)>{{ __('Send Test Notification') }}</button>
            <div class="adm-hint">{{ __('A test notification is written to the current tenant\'s NotificationOutbox and audited as notification_template.test; variable values do not appear in audits or page results.') }}</div>

            @if (is_array($testResult))
                <div class="adm-card" style="margin-top: 12px;">
                    <div class="adm-grid">
                        <div><div class="adm-muted">{{ __('Template Code') }}</div><div class="adm-code">{{ $testResult['template_code'] ?? '' }}</div></div>
                        <div><div class="adm-muted">{{ __('Channel') }}</div><div>{{ implode(', ', is_array($testResult['channels'] ?? null) ? $testResult['channels'] : []) }}</div></div>
                        <div><div class="adm-muted">Outbox ID</div><div>{{ implode(', ', array_map('strval', is_array($testResult['outbox_ids'] ?? null) ? $testResult['outbox_ids'] : [])) ?: '-' }}</div></div>
                        <div><div class="adm-muted">{{ __('Notifications') }}</div><div>{{ is_array($testResult['notifications'] ?? null) ? count($testResult['notifications']) : 0 }}</div></div>
                    </div>
                    @php $testErrors = is_array($testResult['errors'] ?? null) ? $testResult['errors'] : []; @endphp
                    @foreach ($testErrors as $testError)
                        <div class="adm-error">{{ is_array($testError) ? ($testError['code'] ?? '').': '.($testError['message'] ?? '') : (string) $testError }}</div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
</x-filament-panels::page>
