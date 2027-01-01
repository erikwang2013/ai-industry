<x-filament-panels::page>
    <div class="adm-stack">
        @if ($error)
            <div class="adm-flash-err">{{ $error }}</div>
        @endif

        @if ($emptyReason)
            <div class="adm-card">
                <div class="adm-empty">{{ $emptyReason }}</div>
            </div>
        @endif

        @if ($entities !== [])
            <div class="adm-card">
                <div class="adm-tabs">
                    @foreach ($entities as $key)
                        <button
                            type="button"
                            class="adm-tab {{ $entity === $key ? 'adm-tab-active' : '' }}"
                            wire:click="$set('entity', '{{ $key }}')"
                        >
                            {{ $key }}
                        </button>
                    @endforeach
                </div>

                <div class="adm-toolbar" style="margin-top: 12px;">
                    <div class="adm-field" style="flex: 1 1 240px;">
                        <label class="adm-label" for="adm-entity-search">{{ __('Search') }}</label>
                        <input
                            id="adm-entity-search"
                            class="adm-input"
                            type="search"
                            placeholder="{{ __('Type keywords to search automatically') }}"
                            wire:model.live.debounce.300ms="search"
                        >
                    </div>
                    <button type="button" class="adm-btn" wire:click="resetFilters">{{ __('Reset Filters') }}</button>
                    @if ($canCreate)
                        <a class="adm-btn adm-btn-primary" href="{{ \App\Filament\Pages\EntityForm::getUrl(['entity' => $entity]) }}">{{ __('New') }}{{ $entity }}</a>
                    @endif
                </div>

                @if ($search !== '')
                    <div class="adm-hint">
                        {{ __('Search field: ') }}{{ $searchFields !== [] ? implode(', ', $searchFields) : __('None') }}
                    </div>
                @endif
            </div>

            <div class="adm-card">
                <div class="adm-toolbar">
                    <div class="adm-field">
                        <label class="adm-label" for="adm-filter-field">{{ __('Filter Field') }}</label>
                        <select id="adm-filter-field" class="adm-select" wire:model="filterField">
                            <option value="">{{ __('Select a field') }}</option>
                            @foreach ($filterFields as $field)
                                <option value="{{ $field['key'] }}">{{ $field['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="adm-field">
                        <label class="adm-label" for="adm-filter-op">{{ __('Operator') }}</label>
                        <select id="adm-filter-op" class="adm-select" wire:model="filterOp">
                            <option value="eq">{{ __('Equal') }}</option>
                            <option value="ne">{{ __('Not equal') }}</option>
                            <option value="like">{{ __('In') }}</option>
                            <option value="gt">{{ __('Greater than') }}</option>
                            <option value="gte">{{ __('Greater than or equal') }}</option>
                            <option value="lt">{{ __('Less than') }}</option>
                            <option value="lte">{{ __('Less than or equal') }}</option>
                            <option value="in">{{ __('In (comma-separated)') }}</option>
                            <option value="not_in">{{ __('Not in (comma-separated)') }}</option>
                            <option value="is_null">{{ __('Empty / not empty (true/false)') }}</option>
                        </select>
                    </div>
                    <div class="adm-field">
                        <label class="adm-label" for="adm-filter-value">{{ __('Filter Value') }}</label>
                        <input id="adm-filter-value" class="adm-input" type="text" wire:model="filterValue">
                    </div>
                    <button type="button" class="adm-btn adm-btn-primary" wire:click="addFilter">{{ __('Add Filter') }}</button>
                </div>

                @if ($filters !== [])
                    <div class="adm-row" style="margin-top: 8px;">
                        @foreach ($filters as $index => $filter)
                            <span class="adm-badge">
                                {{ $filter['field'] }} {{ $filter['op'] }} {{ $filter['value'] }}
                                <button
                                    type="button"
                                    class="adm-link"
                                    style="border: 0; background: none; cursor: pointer; padding: 0 0 0 4px;"
                                    wire:click="removeFilter({{ $index }})"
                                    aria-label="{{ __('Remove Filter') }}"
                                >×</button>
                            </span>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="adm-card">
                @if ($items === [])
                    <div class="adm-empty">{{ __('No records') }}</div>
                @else
                    <div class="adm-table-wrap">
                        <table class="adm-table">
                            <thead>
                                <tr>
                                    @foreach ($columns as $column)
                                        <th>{{ $column['label'] }}</th>
                                    @endforeach
                                    <th>{{ __('Actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($items as $item)
                                    @php
                                        $rowId = is_numeric($item['id'] ?? null) ? (int) $item['id'] : 0;
                                        $detailUrl = \App\Filament\Pages\EntityDetail::getUrl(['entity' => $entity, 'recordId' => $rowId]);
                                    @endphp
                                    <tr wire:key="row-{{ $rowId }}">
                                        @foreach ($columns as $column)
                                            @php
                                                $key = $column['key'];
                                                $value = $item[$key] ?? null;
                                            @endphp
                                            <td>
                                                @if ($loop->first)
                                                    <a class="adm-link" href="{{ $detailUrl }}">
                                                @endif
                                                @if ($key === 'record_status')
                                                    <span class="adm-badge {{ $value === 'active' ? 'adm-badge-ok' : 'adm-badge-muted' }}">{{ $value ?? '-' }}</span>
                                                @elseif (is_bool($value))
                                                    {{ $value ? __('Yes') : __('No') }}
                                                @elseif (is_array($value))
                                                    {{ \Illuminate\Support\Str::limit((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 60) }}
                                                @elseif ($value === null || $value === '')
                                                    -
                                                @else
                                                    {{ \Illuminate\Support\Str::limit((string) $value, 80) }}
                                                @endif
                                                @if ($loop->first)
                                                    </a>
                                                @endif
                                            </td>
                                        @endforeach
                                        <td>
                                            <div class="adm-row">
                                                <a class="adm-link" href="{{ $detailUrl }}">{{ __('Details') }}</a>
                                                <button
                                                    type="button"
                                                    class="adm-link"
                                                    style="border: 0; background: none; cursor: pointer; padding: 0;"
                                                    wire:click="openLogs('{{ $entity }}', {{ $rowId }})"
                                                >{{ __('Log') }}</button>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="adm-hint" style="margin-top: 10px;">
                        {{ __('Show at most') }} {{ $limit }} {{ __(' records; use search or filters to narrow the results.') }}
                    </div>
                @endif
            </div>

            @include('filament.partials.operation-log-drawer')
        @endif
    </div>
</x-filament-panels::page>
