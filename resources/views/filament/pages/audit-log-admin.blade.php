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
                <h2 class="adm-section-title" style="margin: 0;">审计日志 B12（共 {{ $total }} 条，显示最近 {{ $limit }} 条）</h2>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="resetFilters">重置筛选</button>
            </div>
            <div class="adm-toolbar" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-audit-action">动作前缀</label>
                    <input id="adm-audit-action" class="adm-input" type="search" wire:model.live.debounce.300ms="filterAction" placeholder="输入动作前缀">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-audit-object">对象类型</label>
                    <input id="adm-audit-object" class="adm-input" type="search" wire:model.live.debounce.300ms="filterObjectType" placeholder="如 sys_user">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-audit-result">结果</label>
                    <select id="adm-audit-result" class="adm-select" wire:model.live="filterResult">
                        <option value="">全部</option>
                        <option value="success">success</option>
                        <option value="denied">denied</option>
                        <option value="error">error</option>
                    </select>
                </div>
            </div>
            <div class="adm-hint">B12 审计仅追加；此处只读展示当前租户日志，敏感字段按审计脱敏规则显示为 [REDACTED]。导出 NDJSON 请使用 <code>/api/v1/admin/audit/export</code> 或 <code>php artisan audit:export</code>。</div>
        </div>

        <div class="adm-card">
            @if ($rows === [])
                <div class="adm-empty">暂无审计日志。</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>时间</th>
                                <th>操作人</th>
                                <th>终端</th>
                                <th>动作</th>
                                <th>对象</th>
                                <th>结果</th>
                                <th>原因</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="audit-row-{{ $row['id'] }}">
                                    <td>{{ $row['created_at'] ?? '-' }}</td>
                                    <td>{{ $row['actor'] }}</td>
                                    <td>{{ $row['terminal'] }}</td>
                                    <td><span class="adm-code">{{ $row['action'] }}</span></td>
                                    <td>{{ $row['object'] }}</td>
                                    <td>
                                        <span class="adm-badge {{ $row['result'] === 'success' ? 'adm-badge-ok' : ($row['result'] === 'error' ? 'adm-badge-err' : 'adm-badge-warn') }}">{{ $row['result'] }}</span>
                                    </td>
                                    <td>{{ $row['reason'] ?? '-' }}</td>
                                    <td><button type="button" class="adm-btn adm-btn-sm" wire:click="select({{ $row['id'] }})">详情</button></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        @if (is_array($detail))
            <div class="adm-card">
                <div class="adm-row adm-between">
                    <h2 class="adm-section-title" style="margin: 0;">日志详情 #{{ $detail['id'] }}</h2>
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="closeDetail">关闭</button>
                </div>
                <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
                    <div><div class="adm-muted">时间</div><div>{{ $detail['created_at'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">操作人</div><div>{{ $detail['actor_type'] }} / {{ $detail['actor_id'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">终端 / IP</div><div>{{ $detail['terminal'] }} / {{ $detail['ip'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">动作 / 结果</div><div>{{ $detail['action'] }} / {{ $detail['result'] }}</div></div>
                    <div><div class="adm-muted">对象</div><div>{{ $detail['object_type'] }} / {{ $detail['object_id'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">请求 ID</div><div class="adm-code">{{ $detail['request_id'] }}</div></div>
                    <div><div class="adm-muted">原因</div><div>{{ $detail['reason'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">业务单号</div><div>{{ $detail['business_no'] ?? '-' }}</div></div>
                </div>
                <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
                    <div><div class="adm-label">变更前</div><pre class="adm-code" style="white-space: pre-wrap; word-break: break-word;">{{ $detail['before_json'] ?: '-' }}</pre></div>
                    <div><div class="adm-label">变更后</div><pre class="adm-code" style="white-space: pre-wrap; word-break: break-word;">{{ $detail['after_json'] ?: '-' }}</pre></div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
