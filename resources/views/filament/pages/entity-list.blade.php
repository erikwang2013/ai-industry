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
                        <label class="adm-label" for="adm-entity-search">搜索</label>
                        <input
                            id="adm-entity-search"
                            class="adm-input"
                            type="search"
                            placeholder="输入关键字后自动搜索"
                            wire:model.live.debounce.300ms="search"
                        >
                    </div>
                    <button type="button" class="adm-btn" wire:click="resetFilters">重置筛选</button>
                    @if ($canCreate)
                        <a class="adm-btn adm-btn-primary" href="{{ \App\Filament\Pages\EntityForm::getUrl(['entity' => $entity]) }}">新建{{ $entity }}</a>
                    @endif
                </div>

                @if ($search !== '')
                    <div class="adm-hint">
                        搜索字段：{{ $searchFields !== [] ? implode(', ', $searchFields) : '无' }}
                    </div>
                @endif
            </div>

            <div class="adm-card">
                <div class="adm-toolbar">
                    <div class="adm-field">
                        <label class="adm-label" for="adm-filter-field">筛选字段</label>
                        <select id="adm-filter-field" class="adm-select" wire:model="filterField">
                            <option value="">请选择字段</option>
                            @foreach ($filterFields as $field)
                                <option value="{{ $field['key'] }}">{{ $field['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="adm-field">
                        <label class="adm-label" for="adm-filter-op">运算符</label>
                        <select id="adm-filter-op" class="adm-select" wire:model="filterOp">
                            <option value="eq">等于</option>
                            <option value="ne">不等于</option>
                            <option value="like">包含</option>
                            <option value="gt">大于</option>
                            <option value="gte">大于等于</option>
                            <option value="lt">小于</option>
                            <option value="lte">小于等于</option>
                            <option value="in">属于（逗号分隔）</option>
                            <option value="not_in">不属于（逗号分隔）</option>
                            <option value="is_null">为空/非空（true/false）</option>
                        </select>
                    </div>
                    <div class="adm-field">
                        <label class="adm-label" for="adm-filter-value">筛选值</label>
                        <input id="adm-filter-value" class="adm-input" type="text" wire:model="filterValue">
                    </div>
                    <button type="button" class="adm-btn adm-btn-primary" wire:click="addFilter">添加筛选</button>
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
                                    aria-label="移除筛选"
                                >×</button>
                            </span>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="adm-card">
                @if ($items === [])
                    <div class="adm-empty">暂无记录</div>
                @else
                    <div class="adm-table-wrap">
                        <table class="adm-table">
                            <thead>
                                <tr>
                                    @foreach ($columns as $column)
                                        <th>{{ $column['label'] }}</th>
                                    @endforeach
                                    <th>操作</th>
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
                                                    {{ $value ? '是' : '否' }}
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
                                                <a class="adm-link" href="{{ $detailUrl }}">详情</a>
                                                <button
                                                    type="button"
                                                    class="adm-link"
                                                    style="border: 0; background: none; cursor: pointer; padding: 0;"
                                                    wire:click="openLogs('{{ $entity }}', {{ $rowId }})"
                                                >日志</button>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="adm-hint" style="margin-top: 10px;">
                        最多显示 {{ $limit }} 条记录；请使用搜索或筛选缩小范围。
                    </div>
                @endif
            </div>

            @include('filament.partials.operation-log-drawer')
        @endif
    </div>
</x-filament-panels::page>
