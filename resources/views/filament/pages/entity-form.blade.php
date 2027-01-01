<x-filament-panels::page>
    <div class="adm-stack">
        <div class="adm-card">
            <div class="adm-row adm-between">
                <div class="adm-row">
                    <a class="adm-link" href="{{ $isEdit ? \App\Filament\Pages\EntityDetail::getUrl(['entity' => $entity, 'recordId' => $recordId]) : \App\Filament\Pages\EntityList::getUrl(['entity' => $entity]) }}">{{ __('← Back') }}</a>
                    <h2 class="adm-section-title" style="margin: 0;">{{ $isEdit ? __('Edit') : __('New') }} {{ $entity }}</h2>
                    <span class="adm-badge adm-badge-muted">{{ __('Forms') }} {{ $formCode }}</span>
                    @if ($isEdit)
                        <span class="adm-badge">#{{ $recordId }}</span>
                        <span class="adm-badge">v{{ $version ?? '-' }}</span>
                    @endif
                </div>
                <div class="adm-row">
                    @if ($isEdit)
                        <button type="button" class="adm-btn" wire:click="openLogs('{{ $entity }}', {{ $recordId }})">{{ __('Operation Log') }}</button>
                    @endif
                </div>
            </div>
            @if ($notice)
                <div class="adm-flash-ok" style="margin-top: 10px;">{{ $notice }}</div>
            @endif
            @if ($errorMessage)
                <div class="adm-flash-err" style="margin-top: 10px;">{{ $errorMessage }}</div>
            @endif
            @if (! empty($fieldErrors['__form']))
                <div class="adm-flash-err" style="margin-top: 10px;">
                    @foreach ($fieldErrors['__form'] as $message)
                        <div>{{ $message }}</div>
                    @endforeach
                </div>
            @endif
        </div>

        <div class="adm-card">
            <div class="adm-stack">
                @foreach ($sections as $section)
                    @php
                        $sectionFields = array_values(array_filter(
                            $section['fields'],
                            static fn (string $key): bool => (bool) ($visibleFields[$key] ?? true),
                        ));
                    @endphp
                    @if ($sectionFields !== [])
                        <div>
                            <h3 class="adm-section-title">{{ $section['title'] }}</h3>
                            <div class="adm-grid adm-grid-2">
                                @foreach ($sectionFields as $key)
                                    @php
                                        $field = $schemaFields[$key] ?? null;
                                        $errors = $fieldErrors[$key] ?? [];
                                        $value = $data[$key] ?? null;
                                    @endphp
                                    @if ($field !== null)
                                        <div class="adm-field" wire:key="field-{{ $key }}">
                                            <label class="adm-label" for="adm-field-{{ $key }}">
                                                {{ $field['label'] }}
                                                @if ($field['required'])
                                                    <span style="color: #b91c1c;">*</span>
                                                @endif
                                            </label>

                                            @if ($field['readonly'])
                                                <div class="adm-muted">{{ is_scalar($value) && $value !== '' ? $value : '—' }}</div>
                                            @elseif ($field['type'] === 'attachment')
                                                @if (! empty($attachments[$key]))
                                                    <div class="adm-list">
                                                        @foreach ($attachments[$key] as $attachment)
                                                            <div class="adm-hint">{{ __('Uploaded: ') }}{{ $attachment['filename'] }}({{ $attachment['size_bytes'] }} {{ __(' bytes)') }}</div>
                                                        @endforeach
                                                    </div>
                                                @endif
                                                <input id="adm-field-{{ $key }}" class="adm-input" type="file" wire:model="uploads.{{ $key }}">
                                                <div class="adm-hint" wire:loading wire:target="uploads.{{ $key }}">{{ __('Uploading...') }}</div>
                                                <div class="adm-hint">{{ __('Files are linked to the record after the form is saved.') }}</div>
                                            @elseif ($field['type'] === 'boolean')
                                                <label class="adm-check">
                                                    <input id="adm-field-{{ $key }}" type="checkbox" wire:model.live="data.{{ $key }}">
                                                    <span>{{ $field['label'] }}</span>
                                                </label>
                                            @elseif ($field['type'] === 'enum' || ($field['type'] === 'string' && $field['options'] !== []))
                                                <select id="adm-field-{{ $key }}" class="adm-select" wire:model.live="data.{{ $key }}">
                                                    @if (! $field['required'])
                                                        <option value="">{{ __('Please select') }}</option>
                                                    @endif
                                                    @foreach ($field['options'] as $option)
                                                        <option value="{{ $option['code'] }}" @selected((string) $value === (string) $option['code'])>{{ $option['label'] }}</option>
                                                    @endforeach
                                                </select>
                                            @elseif ($field['type'] === 'reference' && $field['options'] !== [])
                                                <select id="adm-field-{{ $key }}" class="adm-select" wire:model.live="data.{{ $key }}">
                                                    <option value="">{{ __('Please select') }}</option>
                                                    @foreach ($field['options'] as $option)
                                                        <option value="{{ $option['code'] }}" @selected((string) $value === (string) $option['code'])>{{ $option['label'] }}</option>
                                                    @endforeach
                                                </select>
                                            @elseif ($field['type'] === 'text')
                                                <textarea id="adm-field-{{ $key }}" class="adm-textarea" rows="3" wire:model="data.{{ $key }}"></textarea>
                                            @elseif ($field['type'] === 'json')
                                                <textarea id="adm-field-{{ $key }}" class="adm-textarea" rows="3" placeholder='{"key":"value"}' wire:model="data.{{ $key }}"></textarea>
                                            @elseif ($field['type'] === 'date')
                                                <input id="adm-field-{{ $key }}" class="adm-input" type="date" wire:model="data.{{ $key }}">
                                            @elseif ($field['type'] === 'datetime')
                                                <input id="adm-field-{{ $key }}" class="adm-input" type="datetime-local" wire:model="data.{{ $key }}">
                                            @elseif (in_array($field['type'], ['integer', 'bigint'], true))
                                                <input id="adm-field-{{ $key }}" class="adm-input" type="number" step="1" wire:model="data.{{ $key }}">
                                            @elseif ($field['type'] === 'decimal')
                                                <input id="adm-field-{{ $key }}" class="adm-input" type="number" step="any" wire:model="data.{{ $key }}">
                                            @elseif ($field['type'] === 'reference')
                                                <input id="adm-field-{{ $key }}" class="adm-input" type="number" min="1" step="1" wire:model="data.{{ $key }}" placeholder="{{ $field['ref'] ? $field['ref'].' ID' : __('Related record ID') }}">
                                            @else
                                                <input id="adm-field-{{ $key }}" class="adm-input" type="text" wire:model="data.{{ $key }}">
                                            @endif

                                            @if ($field['help'])
                                                <div class="adm-hint">{{ $field['help'] }}</div>
                                            @endif
                                            @if (! empty($field['coding_rule']))
                                                <div class="adm-hint">{{ __('Coding rules: ') }}{{ $field['coding_rule'] }}</div>
                                            @endif
                                            @foreach ($errors as $message)
                                                <div class="adm-error">{{ $message }}</div>
                                            @endforeach
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                        </div>
                    @endif
                @endforeach
            </div>
        </div>

        <div class="adm-card">
            <div class="adm-row adm-between">
                <div class="adm-row">
                    @foreach ($actions as $action)
                        @if (in_array($action['type'], ['custom', 'transition'], true))
                            <button
                                type="button"
                                class="adm-btn"
                                wire:click="openActionModal('{{ $action['code'] }}')"
                                wire:loading.attr="disabled"
                            >{{ $action['label'] }}</button>
                        @else
                            <button
                                type="button"
                                class="adm-btn adm-btn-primary"
                                wire:click="submitForm('{{ $action['code'] }}')"
                                wire:loading.attr="disabled"
                            >{{ $action['label'] }}</button>
                        @endif
                    @endforeach
                    @if ($actions === [])
                        <span class="adm-muted">{{ __('No form actions are available for this account.') }}</span>
                    @endif
                </div>
                @if ($isEdit && $stateActions !== [])
                    <div class="adm-row">
                        <span class="adm-muted">{{ __('State transitions: ') }}</span>
                        @foreach ($stateActions as $transition)
                            <button
                                type="button"
                                class="adm-btn adm-btn-sm"
                                wire:click="openActionModal('{{ $transition }}')"
                                wire:loading.attr="disabled"
                            >{{ $this->transitionLabel($transition) }}</button>
                        @endforeach
                    </div>
                @endif
            </div>

            @if (! $isEdit)
                <div class="adm-hint" style="margin-top: 8px;">{{ __('State transitions can be performed after saving.') }}</div>
            @endif
        </div>

        @if ($modalAction !== '')
            <div class="adm-drawer" role="dialog" aria-modal="true" aria-label="{{ __('Execute Action') }}">
                <div class="adm-drawer-panel">
                    <div class="adm-drawer-header">
                        <div>
                            <strong>{{ __('Execute Action') }}</strong>
                            <span class="adm-muted">{{ $modalAction }}</span>
                        </div>
                        <button type="button" class="adm-btn adm-btn-sm" wire:click="closeActionModal">{{ __('Cancel') }}</button>
                    </div>
                    @if ($modalError)
                        <div class="adm-flash-err" style="margin-bottom: 10px;">{{ $modalError }}</div>
                    @endif
                    <div class="adm-field">
                        <label class="adm-label" for="adm-action-payload">{{ __('Action Parameters (JSON object, optional)') }}</label>
                        <textarea id="adm-action-payload" class="adm-textarea" rows="6" wire:model="modalPayload"></textarea>
                        <div class="adm-hint">{{ __('Parameters are validated against entity field rules and executed via RecordService::action.') }}</div>
                    </div>
                    <div class="adm-row" style="margin-top: 12px;">
                        <button type="button" class="adm-btn adm-btn-primary" wire:click="confirmAction" wire:loading.attr="disabled">{{ __('Confirm Execute') }}</button>
                        <button type="button" class="adm-btn" wire:click="closeActionModal">{{ __('Cancel') }}</button>
                    </div>
                </div>
            </div>
        @endif

        @include('filament.partials.operation-log-drawer')
    </div>
</x-filament-panels::page>
