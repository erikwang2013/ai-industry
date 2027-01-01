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

        @if ($dashboards !== [])
            <div class="adm-card">
                <div class="adm-tabs">
                    @foreach ($dashboards as $dashboard)
                        <button
                            type="button"
                            class="adm-tab {{ $activeCode === $dashboard['code'] ? 'adm-tab-active' : '' }}"
                            wire:click="$set('code', '{{ $dashboard['code'] }}')"
                        >
                            {{ $dashboard['name'] }}
                        </button>
                    @endforeach
                </div>

                <div class="adm-toolbar">
                    <div class="adm-field">
                        <label class="adm-label" for="adm-dash-from">{{ __('Start Date') }}</label>
                        <input id="adm-dash-from" class="adm-input" type="date" wire:model="dateFrom">
                    </div>
                    <div class="adm-field">
                        <label class="adm-label" for="adm-dash-to">{{ __('End Date') }}</label>
                        <input id="adm-dash-to" class="adm-input" type="date" wire:model="dateTo">
                    </div>
                    <button type="button" class="adm-btn adm-btn-primary" wire:click="$refresh" wire:loading.attr="disabled">{{ __('Refresh') }}</button>
                    @if ($generatedAt)
                        <span class="adm-hint" style="margin: 0 0 8px;">{{ __('Generated at: ') }}{{ $generatedAt }}</span>
                    @endif
                </div>
            </div>

            @if (is_array($widgets))
                @forelse ($widgets as $widget)
                    <div class="adm-card">
                        <div class="adm-row adm-between" style="margin-bottom: 12px;">
                            <h3 class="adm-section-title" style="margin: 0;">{{ $widget['title'] ?: $widget['key'] }}</h3>
                            <div class="adm-row">
                                <span class="adm-badge adm-badge-muted">{{ $widget['type'] }}</span>
                                <span class="adm-badge">{{ __('Total') }} {{ $widget['total'] ?? 0 }}</span>
                            </div>
                        </div>

                        @php
                            $widgetData = is_array($widget['data'] ?? null) ? $widget['data'] : [];
                            $labels = is_array($widgetData['labels'] ?? null) ? $widgetData['labels'] : [];
                            $series = is_array($widgetData['series'] ?? null) ? $widgetData['series'] : [];
                            $items = is_array($widgetData['items'] ?? null) ? $widgetData['items'] : [];
                        @endphp

                        @if ($labels !== [] && $series !== [])
                            @foreach ($series as $oneSeries)
                                @php
                                    $values = is_array($oneSeries['data'] ?? null) ? $oneSeries['data'] : [];
                                    $numeric = array_map(static fn ($value) => is_numeric($value) ? (float) $value : 0.0, $values);
                                    $max = $numeric !== [] ? max($numeric) : 0.0;
                                @endphp
                                <div class="adm-hint" style="margin: 0 0 6px;">{{ __('Metric: ') }}{{ $oneSeries['name'] ?? '' }}</div>
                                @foreach ($labels as $index => $label)
                                    @php
                                        $value = $values[$index] ?? null;
                                        $width = $max > 0 && is_numeric($value) ? max(2, (int) round(((float) $value / $max) * 100)) : 0;
                                    @endphp
                                    <div class="adm-bar-row">
                                        <div title="{{ is_scalar($label) ? $label : '' }}">{{ is_scalar($label) ? $label : '-' }}</div>
                                        <div class="adm-bar-track">
                                            <div class="adm-bar-fill" style="width: {{ $width }}%;"></div>
                                        </div>
                                        <div class="adm-bar-value">{{ is_scalar($value) ? $value : '-' }}</div>
                                    </div>
                                @endforeach
                            @endforeach
                        @elseif ($items !== [])
                            <div class="adm-table-wrap">
                                <table class="adm-table">
                                    <thead>
                                        <tr>
                                            @foreach (array_keys((array) $items[0]) as $column)
                                                <th>{{ $column }}</th>
                                            @endforeach
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach (array_slice($items, 0, 50) as $item)
                                            <tr>
                                                @foreach (array_keys((array) $items[0]) as $column)
                                                    @php $cell = is_array($item) ? ($item[$column] ?? null) : null; @endphp
                                                    <td>
                                                        @if (is_bool($cell))
                                                            {{ $cell ? 'true' : 'false' }}
                                                        @elseif (is_array($cell))
                                                            {{ json_encode($cell, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}
                                                        @else
                                                            {{ $cell ?? '-' }}
                                                        @endif
                                                    </td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @else
                            <div class="adm-empty">{{ __('No data') }}</div>
                        @endif
                    </div>
                @empty
                    <div class="adm-card">
                        <div class="adm-empty">{{ __('This dashboard has no widget data.') }}</div>
                    </div>
                @endforelse
            @endif
        @endif
    </div>
</x-filament-panels::page>
