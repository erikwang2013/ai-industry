<x-filament-panels::page>
    <div class="adm-stack">
        <div class="adm-card">
            <div class="adm-row adm-between">
                <div class="adm-row">
                    <a class="adm-link" href="{{ \App\Filament\Pages\EntityList::getUrl(['entity' => $entity]) }}">← 返回列表</a>
                    <h2 class="adm-section-title" style="margin: 0;">{{ $recordTitle }}</h2>
                    <span class="adm-badge adm-badge-muted">{{ $entity }} #{{ $recordId }}</span>
                    <span class="adm-badge {{ ($record['record_status'] ?? '') === 'active' ? 'adm-badge-ok' : 'adm-badge-muted' }}">
                        {{ $record['record_status'] ?? '-' }}
                    </span>
                    <span class="adm-badge">v{{ $record['version'] ?? '-' }}</span>
                </div>
                <div class="adm-row">
                    <button type="button" class="adm-btn" wire:click="openLogs('{{ $entity }}', {{ $recordId }})">操作日志</button>
                    @if ($canEdit)
                        <a class="adm-btn adm-btn-primary" href="{{ \App\Filament\Pages\EntityForm::getUrl(['entity' => $entity, 'recordId' => $recordId]) }}">编辑</a>
                    @endif
                </div>
            </div>
        </div>

        <div class="adm-card">
            <h3 class="adm-section-title">字段信息</h3>
            <div class="adm-grid">
                @foreach ($fieldDefs as $field)
                    <div class="adm-kv" wire:key="field-{{ $field['key'] }}">
                        <div class="adm-label">{{ $field['label'] }}</div>
                        <div>
                            @if ($field['key'] === 'record_status')
                                <span class="adm-badge {{ $field['value'] === 'active' ? 'adm-badge-ok' : 'adm-badge-muted' }}">{{ $field['value'] }}</span>
                            @elseif (is_bool($field['value']))
                                {{ $field['value'] ? '是' : '否' }}
                            @elseif (is_array($field['value']))
                                <pre class="adm-pre">{{ json_encode($field['value'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                            @elseif ($field['value'] === null || $field['value'] === '')
                                <span class="adm-muted">—</span>
                            @else
                                {{ $field['value'] }}
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        @if ($relations !== [])
            <div class="adm-card">
                <h3 class="adm-section-title">关联摘要</h3>
                <div class="adm-stack">
                    @foreach ($relations as $relation)
                        <div class="adm-row adm-between" wire:key="rel-{{ $relation['field'] }}">
                            <div class="adm-row">
                                <span class="adm-muted">{{ $relation['label'] }}</span>
                                @if ($relation['url'])
                                    <a class="adm-link" href="{{ $relation['url'] }}">{{ $relation['summary'] }}</a>
                                @else
                                    <span>{{ $relation['summary'] }}</span>
                                @endif
                            </div>
                            <span class="adm-muted">{{ $relation['field'] }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        @if ($attachments !== [])
            <div class="adm-card">
                <h3 class="adm-section-title">附件</h3>
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>文件名</th>
                                <th>字段</th>
                                <th>类型</th>
                                <th>大小（字节）</th>
                                <th>敏感级别</th>
                                <th>上传时间</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($attachments as $attachment)
                                <tr wire:key="att-{{ $attachment['id'] }}">
                                    <td>{{ $attachment['filename'] }}</td>
                                    <td>{{ $attachment['field_code'] ?? '-' }}</td>
                                    <td>{{ $attachment['mime'] }}</td>
                                    <td class="adm-num">{{ $attachment['size_bytes'] }}</td>
                                    <td>{{ $attachment['sensitivity_level'] }}</td>
                                    <td>{{ $attachment['created_at'] ?? '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @include('filament.partials.operation-log-drawer')
    </div>
</x-filament-panels::page>
