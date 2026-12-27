@if ($logsOpen)
    @php
        $logRows = $this->logRows();
    @endphp
    <div class="adm-drawer" role="dialog" aria-modal="true" aria-label="操作日志">
        <div class="adm-drawer-panel">
            <div class="adm-drawer-header">
                <div>
                    <strong>操作日志</strong>
                    <span class="adm-muted">{{ $logObjectType }} #{{ $logObjectId }}</span>
                </div>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="closeLogs">关闭</button>
            </div>

            <div class="adm-toolbar">
                <div class="adm-field">
                    <label class="adm-label" for="adm-log-action">动作</label>
                    <input id="adm-log-action" class="adm-input" type="text" placeholder="如 record.update" wire:model.live="logAction">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-log-result">结果</label>
                    <select id="adm-log-result" class="adm-select" wire:model.live="logResult">
                        <option value="">全部</option>
                        <option value="success">success</option>
                        <option value="error">error</option>
                        <option value="denied">denied</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-log-from">开始日期</label>
                    <input id="adm-log-from" class="adm-input" type="date" wire:model.live="logFrom">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-log-to">结束日期</label>
                    <input id="adm-log-to" class="adm-input" type="date" wire:model.live="logTo">
                </div>
                <button type="button" class="adm-btn" wire:click="resetLogFilters">清空条件</button>
            </div>

            @if ($logRows === [])
                <div class="adm-empty">未找到匹配的操作日志</div>
            @else
                <div class="adm-stack">
                    @foreach ($logRows as $row)
                        <div class="adm-card" wire:key="log-{{ $row['id'] }}">
                            <div class="adm-row adm-between">
                                <div class="adm-row">
                                    <span class="adm-badge {{ $row['result'] === 'success' ? 'adm-badge-ok' : ($row['result'] === 'error' ? 'adm-badge-err' : 'adm-badge-warn') }}">
                                        {{ $row['result'] }}
                                    </span>
                                    <strong>{{ $row['action'] }}</strong>
                                    <span class="adm-muted">{{ $row['created_at'] }}</span>
                                </div>
                                <div class="adm-row adm-muted">
                                    <span>{{ $row['actor_type'] }} #{{ $row['actor_id'] ?? '-' }}</span>
                                    <span>终端 {{ $row['terminal'] }}</span>
                                </div>
                            </div>
                            @if ($row['reason'])
                                <div class="adm-hint">原因：{{ $row['reason'] }}</div>
                            @endif
                            @if ($row['before'] !== null)
                                <div class="adm-hint" style="margin-top: 8px;">变更前（已脱敏）</div>
                                <pre class="adm-pre">{{ json_encode($row['before'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                            @endif
                            @if ($row['after'] !== null)
                                <div class="adm-hint" style="margin-top: 8px;">变更后（已脱敏）</div>
                                <pre class="adm-pre">{{ json_encode($row['after'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
@endif
