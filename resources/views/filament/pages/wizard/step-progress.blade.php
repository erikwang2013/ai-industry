<div class="adm-card">
    <h3 class="adm-section-title">INIT6 安装进度与日志</h3>
    <div class="adm-hint" style="margin-top: 0;">通过 PackOperationService 读取当前租户可见的 B6 操作记录，路径已由服务层脱敏；失败时展示回滚日志。</div>

    @if (! is_array($operation))
        <div class="adm-row" style="margin-top: 12px;">
            <button type="button" class="adm-btn adm-btn-primary" wire:click="refreshOperation" wire:loading.attr="disabled" @disabled(! $canRead)>刷新进度</button>
        </div>
    @else
        @php
            $opStatus = is_string($operation['status'] ?? null) ? $operation['status'] : '';
            $steps = is_array($operation['steps'] ?? null) ? $operation['steps'] : [];
            $rollbackLog = is_array($operation['rollback_log'] ?? null) ? $operation['rollback_log'] : [];
            $rollbackPlan = is_array($operation['rollback_plan'] ?? null) ? $operation['rollback_plan'] : [];
            $inProgress = in_array($opStatus, ['pending', 'running'], true);
        @endphp

        <div class="adm-row" style="margin-top: 12px;" @if ($inProgress) wire:poll.3s="refreshOperation" @endif>
            <span class="adm-badge {{ $opStatus === 'succeeded' ? 'adm-badge-ok' : ($opStatus === 'failed' ? 'adm-badge-err' : 'adm-badge-warn') }}">{{ $opStatus }}</span>
            <span class="adm-badge adm-badge-muted">操作 #{{ $operation['id'] ?? 0 }}</span>
            <span class="adm-badge">{{ $operation['op_type'] ?? '' }}</span>
            @if ($inProgress)
                <span class="adm-hint" style="margin: 0;">任务执行中，自动刷新中...</span>
            @endif
        </div>

        @if (! empty($operation['error_message']))
            <div class="adm-flash-err" style="margin-top: 10px;">{{ $operation['error_message'] }}</div>
        @endif

        <div class="adm-grid" style="margin-top: 12px;">
            <div><div class="adm-muted">租户 ID</div><div>{{ $operation['tenant_id'] ?? '-' }}</div></div>
            <div><div class="adm-muted">目标包</div><div>{{ $operation['to_pack_id'] ?? '-' }} v{{ $operation['to_version'] ?? '-' }}</div></div>
            <div><div class="adm-muted">请求人 / 执行人</div><div>{{ $operation['requested_by'] ?? '-' }} / {{ $operation['executed_by'] ?? '-' }}</div></div>
            <div><div class="adm-muted">幂等键</div><div class="adm-code">{{ $operation['idempotency_key'] ?? '-' }}</div></div>
            <div><div class="adm-muted">创建时间</div><div>{{ $operation['created_at'] ?? '-' }}</div></div>
            <div><div class="adm-muted">开始 / 结束</div><div>{{ $operation['started_at'] ?? '-' }} / {{ $operation['finished_at'] ?? '-' }}</div></div>
            <div><div class="adm-muted">回滚点</div><div class="adm-code">{{ $operation['rollback_point'] ?? '-' }}</div></div>
            <div><div class="adm-muted">重放确认</div><div>{{ $replayed ? '是（幂等重放）' : '否' }}</div></div>
        </div>

        <h4 class="adm-section-title" style="margin-top: 14px;">步骤日志（{{ count($steps) }}）</h4>
        @if ($steps === [])
            <div class="adm-muted">暂无步骤日志</div>
        @else
            <div class="adm-table-wrap">
                <table class="adm-table">
                    <thead><tr><th>步骤</th><th>状态</th><th>时间</th><th>详情</th></tr></thead>
                    <tbody>
                        @foreach ($steps as $entry)
                            @php $entry = is_array($entry) ? $entry : []; @endphp
                            <tr>
                                <td class="adm-code">{{ $entry['step'] ?? '' }}</td>
                                <td>{{ $entry['status'] ?? $entry['result'] ?? '' }}</td>
                                <td>{{ $entry['at'] ?? $entry['timestamp'] ?? '' }}</td>
                                <td class="adm-code">{{ isset($entry['detail']) ? (is_scalar($entry['detail']) ? $entry['detail'] : json_encode($entry['detail'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) : '-' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <h4 class="adm-section-title" style="margin-top: 14px;">回滚计划与回滚日志</h4>
        <div class="adm-hint" style="margin-top: 4px;">回滚计划：{{ $rollbackPlan !== [] ? implode(', ', array_map(static fn ($item) => is_scalar($item) ? (string) $item : json_encode($item, JSON_UNESCAPED_UNICODE), $rollbackPlan)) : '无' }}</div>
        @if ($rollbackLog !== [])
            <div class="adm-flash-err" style="margin-top: 8px;">
                @foreach ($rollbackLog as $entry)
                    <div class="adm-code">{{ is_array($entry) ? json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $entry }}</div>
                @endforeach
            </div>
        @else
            <div class="adm-hint">无回滚日志</div>
        @endif

        <div class="adm-row" style="margin-top: 14px;">
            <button type="button" class="adm-btn" wire:click="refreshOperation" wire:loading.attr="disabled" @disabled(! $canRead)>刷新进度</button>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="goToHealth" wire:loading.attr="disabled" @disabled(! $canRead)>
                下一步：健康检查（INIT8）
            </button>
        </div>
    @endif
</div>
