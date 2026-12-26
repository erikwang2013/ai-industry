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
                <h2 class="adm-section-title" style="margin: 0;">Agent 运行记录（共 {{ $total }} 条，显示最近 {{ $limit }} 条）</h2>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="resetFilters">重置筛选</button>
            </div>
            <div class="adm-toolbar" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-agent-code">Agent 编码</label>
                    <input id="adm-agent-code" class="adm-input" type="search" wire:model.live.debounce.300ms="filterAgent" placeholder="如 sales_assistant">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-agent-status">运行状态</label>
                    <select id="adm-agent-status" class="adm-select" wire:model.live="filterStatus">
                        <option value="">全部</option>
                        <option value="running">running</option>
                        <option value="succeeded">succeeded</option>
                        <option value="failed">failed</option>
                        <option value="schema_failed">schema_failed</option>
                        <option value="blocked">blocked</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-agent-feedback">用户反馈</label>
                    <select id="adm-agent-feedback" class="adm-select" wire:model.live="filterFeedback">
                        <option value="">全部</option>
                        <option value="accept">accept</option>
                        <option value="reject">reject</option>
                        <option value="correct">correct</option>
                        <option value="none">未反馈</option>
                    </select>
                </div>
            </div>
            <div class="adm-hint">只读视图：Agent 运行与用户反馈由运行服务写入；输入/输出中的敏感字段按审计脱敏规则显示为 [REDACTED]。</div>
        </div>

        <div class="adm-card">
            @if ($rows === [])
                <div class="adm-empty">暂无 Agent 运行记录。</div>
                <div class="adm-hint" style="text-align: center;">当前租户尚无 Agent 运行或反馈数据。运行记录会在 Agent 任务执行后出现在这里。</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>创建时间</th>
                                <th>Agent</th>
                                <th>触发</th>
                                <th>状态</th>
                                <th>模型 / 提示词版本</th>
                                <th>Token（入/出）</th>
                                <th>成本</th>
                                <th>用户反馈</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="agent-run-{{ $row['id'] }}">
                                    <td>{{ $row['created_at'] ?? '-' }}</td>
                                    <td><span class="adm-code">{{ $row['agent_code'] }}</span></td>
                                    <td>{{ $row['trigger_type'] }}<div class="adm-muted">{{ $row['trigger_source'] }}</div></td>
                                    <td>
                                        <span class="adm-badge {{ $row['status'] === 'succeeded' ? 'adm-badge-ok' : (in_array($row['status'], ['failed', 'schema_failed', 'blocked'], true) ? 'adm-badge-err' : 'adm-badge-muted') }}">{{ $row['status'] }}</span>
                                    </td>
                                    <td>{{ $row['model'] ?? '-' }}<div class="adm-muted">{{ $row['prompt_version'] ?? '-' }}</div></td>
                                    <td>{{ $row['token_input'] }} / {{ $row['token_output'] }}</td>
                                    <td>{{ $row['cost'] }}</td>
                                    <td>
                                        @if ($row['feedback_type'])
                                            <span class="adm-badge {{ $row['feedback_type'] === 'accept' ? 'adm-badge-ok' : ($row['feedback_type'] === 'reject' ? 'adm-badge-err' : 'adm-badge-warn') }}">{{ $row['feedback_type'] }}</span>
                                        @else
                                            <span class="adm-muted">-</span>
                                        @endif
                                    </td>
                                    <td>
                                        <button type="button" class="adm-btn adm-btn-sm" wire:click="select({{ $row['id'] }})">详情</button>
                                    </td>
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
                    <h2 class="adm-section-title" style="margin: 0;">运行详情 #{{ $detail['id'] }}</h2>
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="closeDetail">关闭</button>
                </div>
                <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
                    <div><div class="adm-muted">Agent 编码</div><div class="adm-code">{{ $detail['agent_code'] }}</div></div>
                    <div><div class="adm-muted">状态</div><div>{{ $detail['status'] }}</div></div>
                    <div><div class="adm-muted">触发方式 / 来源</div><div>{{ $detail['trigger_type'] }} / {{ $detail['trigger_source'] }}</div></div>
                    <div><div class="adm-muted">模型 / 提示词版本</div><div>{{ $detail['model'] ?? '-' }} / {{ $detail['prompt_version'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">报表类型</div><div>{{ $detail['report_type'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">成本</div><div>{{ $detail['cost'] }}</div></div>
                    <div><div class="adm-muted">Token（入 / 出）</div><div>{{ $detail['token_input'] }} / {{ $detail['token_output'] }}</div></div>
                    <div><div class="adm-muted">开始 / 结束</div><div>{{ $detail['started_at'] ?? '-' }} / {{ $detail['finished_at'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">用户反馈</div><div>{{ $detail['feedback_type'] ?? '未反馈' }}</div></div>
                    <div><div class="adm-muted">反馈备注</div><div>{{ $detail['feedback_note'] ?? '-' }}</div></div>
                </div>
                @if ($detail['error'])
                    <div class="adm-field">
                        <div class="adm-label">错误信息</div>
                        <div class="adm-error">{{ $detail['error'] }}</div>
                    </div>
                @endif
                <div class="adm-field">
                    <div class="adm-label">输入摘要（已脱敏）</div>
                    <pre class="adm-pre">{{ $detail['input_summary'] }}</pre>
                </div>
                <div class="adm-field">
                    <div class="adm-label">输出（已脱敏）</div>
                    @if ($detail['output_json'] === null)
                        <div class="adm-muted">无输出。</div>
                    @else
                        <pre class="adm-pre">{{ $detail['output_json'] }}</pre>
                    @endif
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
