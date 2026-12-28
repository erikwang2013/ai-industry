<x-filament-panels::page>
    <div class="adm-stack">
        @if ($notice)
            <div class="adm-flash-ok">{{ $notice }}</div>
        @endif
        @if ($errorMessage)
            <div class="adm-flash-err">{{ $errorMessage }}</div>
        @endif

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">
                    队列与任务监控
                    @if (is_array($overview) && isset($overview['status']))
                        <span class="adm-badge {{ ($overview['status'] ?? '') === 'ok' ? 'adm-badge-ok' : (($overview['status'] ?? '') === 'critical' ? 'adm-badge-err' : 'adm-badge-warn') }}">{{ strtoupper((string) $overview['status']) }}</span>
                    @endif
                </h2>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="refresh">刷新</button>
            </div>
            <div class="adm-hint">驱动 {{ $overview['driver'] ?? '-' }} · 状态 {{ $overview['status'] ?? '-' }} · 阈值：积压 {{ $overview['thresholds']['queue_backlog'] ?? '-' }} / 最久等待 {{ $overview['thresholds']['queue_oldest_seconds'] ?? '-' }} 秒 / 24h 失败 {{ $overview['thresholds']['failed_jobs'] ?? '-' }}</div>
            @if (! ($overview['available'] ?? true))
                <div class="adm-empty">当前队列驱动不是 database，队列积压统计已跳过。</div>
            @else
                <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
                    <div><div class="adm-muted">待处理任务</div><div><strong>{{ $overview['pending'] ?? 0 }}</strong></div></div>
                    <div><div class="adm-muted">最久等待（秒）</div><div><strong>{{ $overview['oldest_seconds'] ?? 0 }}</strong></div></div>
                    <div><div class="adm-muted">失败任务总数</div><div><strong>{{ $overview['failed_total'] ?? 0 }}</strong></div></div>
                    <div><div class="adm-muted">24 小时失败</div><div><strong>{{ $overview['failed_24h'] ?? 0 }}</strong></div></div>
                    <div><div class="adm-muted">7 天失败</div><div><strong>{{ $overview['failed_7d'] ?? 0 }}</strong></div></div>
                </div>
            @endif
        </div>

        @if (($overview['queues'] ?? []) !== [])
            <div class="adm-card">
                <h2 class="adm-section-title">队列积压</h2>
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>队列</th>
                                <th>待处理</th>
                                <th>最久等待（秒）</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($overview['queues'] as $queue)
                                <tr wire:key="queue-{{ $queue['queue'] }}">
                                    <td><span class="adm-code">{{ $queue['queue'] }}</span></td>
                                    <td>{{ $queue['pending'] }}</td>
                                    <td>{{ $queue['oldest_seconds'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">失败任务（{{ count($failed) }} 条）</h2>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="resetFilters">重置筛选</button>
            </div>
            <div class="adm-toolbar" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-queue-filter">队列</label>
                    <select id="adm-queue-filter" class="adm-select" wire:model.live="filterQueue" wire:change="refresh">
                        <option value="">全部</option>
                        @foreach ($failedQueues as $queueName)
                            <option value="{{ $queueName }}">{{ $queueName }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="adm-hint">只展示最近 100 条失败任务；重试会通过 <code>queue:retry</code> 重新入队并写入审计日志（<code>queue.retry</code>），不展示原始载荷与堆栈。</div>
            @if ($failed === [])
                <div class="adm-empty">暂无失败任务。</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>失败时间</th>
                                <th>队列</th>
                                <th>任务</th>
                                <th>异常摘要</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($failed as $row)
                                <tr wire:key="failed-{{ $row['uuid'] }}">
                                    <td>{{ $row['failed_at'] }}</td>
                                    <td><span class="adm-code">{{ $row['queue'] }}</span></td>
                                    <td>{{ $row['job'] }}</td>
                                    <td>{{ $row['exception'] ?: '-' }}</td>
                                    <td>
                                        @if ($canRetry)
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="retryFailedJob('{{ $row['uuid'] }}')" wire:confirm="确认重试该失败任务？">重试</button>
                                        @else
                                            <span class="adm-muted">只读</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</x-filament-panels::page>
