<x-filament-panels::page>
    <div class="adm-stack">
        @if ($error)
            <div class="adm-flash-err">{{ $error }}</div>
        @endif

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">已发布行业包（共 {{ count($packs) }} 个）</h2>
                <a class="adm-btn adm-btn-primary" href="{{ \App\Filament\Pages\TenantWizard::getUrl() }}">新建租户向导</a>
            </div>

            @if ($packs === [])
                <div class="adm-empty">暂无已发布的行业包。</div>
            @else
                <div class="adm-table-wrap" style="margin-top: 12px;">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>包编码</th>
                                <th>名称</th>
                                <th>版本</th>
                                <th>状态</th>
                                <th>主实体</th>
                                <th>初始状态</th>
                                <th>资源统计</th>
                                <th>摘要</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($packs as $pack)
                                @php
                                    $counts = is_array($pack['resources'] ?? null) ? $pack['resources'] : [];
                                    $process = is_array($pack['process'] ?? null) ? $pack['process'] : [];
                                @endphp
                                <tr wire:key="pack-{{ $pack['pack_id'] }}-{{ $pack['version'] }}">
                                    <td><strong>{{ $pack['pack_id'] }}</strong></td>
                                    <td>{{ $pack['name'] ?? '' }}</td>
                                    <td>{{ $pack['version'] ?? '' }}</td>
                                    <td><span class="adm-badge adm-badge-ok">{{ $pack['status'] ?? '' }}</span></td>
                                    <td>{{ $pack['main_entity'] ?? '-' }}</td>
                                    <td>{{ $process['initial'] ?? '-' }}</td>
                                    <td>
                                        表 {{ $counts['tables'] ?? 0 }} · 角色 {{ $counts['roles'] ?? 0 }}
                                        · 表单 {{ $counts['forms'] ?? 0 }} · 自动化 {{ $counts['automations'] ?? 0 }}
                                        · Agent {{ $counts['agents'] ?? 0 }} · 看板 {{ $counts['dashboards'] ?? 0 }}
                                        · 字典 {{ $counts['dictionaries'] ?? 0 }}
                                    </td>
                                    <td>{{ $pack['description'] ?? '' }}</td>
                                    <td>
                                        <button
                                            type="button"
                                            class="adm-btn adm-btn-sm"
                                            wire:click="showPack('{{ $pack['pack_id'] }}', '{{ $pack['version'] ?? '' }}')"
                                        >查看清单</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        @if (is_array($detail))
            @php
                $packProcess = is_array($detail['process'] ?? null) ? $detail['process'] : [];
                $states = is_array($packProcess['states'] ?? null) ? $packProcess['states'] : [];
                $transitions = is_array($packProcess['transitions'] ?? null) ? $packProcess['transitions'] : [];
                $resources = is_array($detail['resources'] ?? null) ? $detail['resources'] : [];
                $packDetail = is_array($detail['detail'] ?? null) ? $detail['detail'] : [];
                $entities = is_array($packDetail['entities'] ?? null) ? $packDetail['entities'] : [];
                $sections = [
                    'roles' => '角色',
                    'forms' => '表单',
                    'automations' => '自动化',
                    'agents' => 'Agent',
                    'dashboards' => '看板',
                    'dictionaries' => '字典',
                    'coding_rules' => '编码规则',
                ];
            @endphp
            <div class="adm-card">
                <div class="adm-row adm-between">
                    <div class="adm-row">
                        <h2 class="adm-section-title" style="margin: 0;">清单详情：{{ $detail['pack_id'] }} v{{ $detail['version'] }}</h2>
                        <span class="adm-badge">{{ $detail['name'] ?? '' }}</span>
                    </div>
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="clearPack">关闭</button>
                </div>

                <div class="adm-grid" style="margin-top: 12px;">
                    <div><div class="adm-muted">描述</div><div>{{ $detail['description'] ?? '' }}</div></div>
                    <div><div class="adm-muted">主对象</div><div>{{ $detail['main_entity'] ?? '-' }} / {{ $detail['main_table'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">核心版本要求</div><div>{{ $detail['core_version_range'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">Schema 兼容</div><div>{{ is_array($detail['schema_compat'] ?? null) ? implode(', ', array_map('strval', $detail['schema_compat'])) : '-' }}</div></div>
                    <div><div class="adm-muted">清单校验和</div><div class="adm-code">{{ $detail['manifest_checksum'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">能力要求</div><div>{{ is_array($detail['capabilities_required'] ?? null) && $detail['capabilities_required'] !== [] ? implode(', ', array_map('strval', $detail['capabilities_required'])) : '-' }}</div></div>
                    <div><div class="adm-muted">发布时间</div><div>{{ $detail['published_at'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">资源统计</div><div>表 {{ $resources['tables'] ?? 0 }} / 角色 {{ $resources['roles'] ?? 0 }} / 表单 {{ $resources['forms'] ?? 0 }} / 自动化 {{ $resources['automations'] ?? 0 }} / Agent {{ $resources['agents'] ?? 0 }} / 看板 {{ $resources['dashboards'] ?? 0 }} / 字典 {{ $resources['dictionaries'] ?? 0 }}</div></div>
                </div>

                <h3 class="adm-section-title" style="margin-top: 16px;">实体</h3>
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead><tr><th>key</th><th>表名</th><th>编码</th><th>字段数</th></tr></thead>
                        <tbody>
                            @forelse ($entities as $entity)
                                <tr>
                                    <td>{{ $entity['key'] ?? '' }}</td>
                                    <td>{{ $entity['table'] ?? '' }}</td>
                                    <td>{{ $entity['code'] ?? '-' }}</td>
                                    <td>{{ $entity['fields'] ?? 0 }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4">无实体定义</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <h3 class="adm-section-title" style="margin-top: 16px;">流程状态</h3>
                <div class="adm-row" style="margin-bottom: 8px;">
                    @foreach ($states as $state)
                        <span class="adm-badge {{ ($state['is_terminal'] ?? false) ? 'adm-badge-muted' : '' }}">
                            {{ $state['code'] ?? '' }} {{ $state['label'] ?? '' }}{{ ($state['is_terminal'] ?? false) ? '（终态）' : '' }}
                        </span>
                    @endforeach
                </div>
                @if ($transitions !== [])
                    <div class="adm-hint" style="margin-top: 0;">
                        @foreach ($transitions as $transition)
                            <span class="adm-code">{{ $transition['code'] ?? '' }}: {{ implode(',', is_array($transition['from'] ?? null) ? array_map('strval', $transition['from']) : []) }} → {{ $transition['to'] ?? '' }}</span>@if (! $loop->last) &nbsp;|&nbsp; @endif
                        @endforeach
                    </div>
                @endif

                <div class="adm-grid" style="margin-top: 16px;">
                    @foreach ($sections as $key => $label)
                        @php $items = is_array($packDetail[$key] ?? null) ? $packDetail[$key] : []; @endphp
                        <div>
                            <h3 class="adm-section-title">{{ $label }}（{{ count($items) }}）</h3>
                            @forelse ($items as $item)
                                <div class="adm-hint" style="margin-top: 2px;">{{ $item['code'] ?? '' }} · {{ $item['name'] ?? '' }}</div>
                            @empty
                                <div class="adm-muted">无</div>
                            @endforelse
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
