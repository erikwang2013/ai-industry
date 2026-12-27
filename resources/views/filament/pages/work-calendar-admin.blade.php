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
                <h2 class="adm-section-title" style="margin: 0;">工作日历（{{ count($rows) }} 条）</h2>
                <div class="adm-row">
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="resetFilters">重置筛选</button>
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="newEntry">新增槽位</button>
                </div>
            </div>
            <div class="adm-toolbar" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-from">开始日期</label>
                    <input id="adm-wc-from" class="adm-input" type="date" wire:model.live="from">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-to">结束日期</label>
                    <input id="adm-wc-to" class="adm-input" type="date" wire:model.live="to">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-dept">部门 ID</label>
                    <input id="adm-wc-dept" class="adm-input" type="text" wire:model.live.debounce.300ms="filterDeptId" placeholder="可选">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-equipment">设备 ID</label>
                    <input id="adm-wc-equipment" class="adm-input" type="text" wire:model.live.debounce.300ms="filterEquipmentId" placeholder="可选">
                </div>
            </div>
            <div class="adm-hint">同一 (租户, 日期, 班次, 部门, 设备) 槽位重复保存会覆盖更新；未配置日期默认按周一至周五工作制。</div>
        </div>

        <div class="adm-card">
            @if ($rows === [])
                <div class="adm-empty">暂无工作日历记录。</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>日期</th>
                                <th>是否工作日</th>
                                <th>班次</th>
                                <th>开始 / 结束</th>
                                <th>可用工时</th>
                                <th>部门 / 设备</th>
                                <th>备注</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="wc-{{ $row['id'] }}">
                                    <td>{{ $row['date'] }}</td>
                                    <td>
                                        <span class="adm-badge {{ $row['is_workday'] ? 'adm-badge-ok' : 'adm-badge-muted' }}">{{ $row['is_workday'] ? '工作日' : '休息日' }}</span>
                                    </td>
                                    <td><span class="adm-code">{{ $row['shift_code'] }}</span></td>
                                    <td>{{ $row['start_time'] ?? '-' }} / {{ $row['end_time'] ?? '-' }}</td>
                                    <td>{{ $row['available_hours'] }}</td>
                                    <td>{{ $row['dept_id'] !== null ? '部门 '.$row['dept_id'] : '-' }} / {{ $row['equipment_id'] !== null ? '设备 '.$row['equipment_id'] : '-' }}</td>
                                    <td>{{ $row['note'] ?? '-' }}</td>
                                    <td>
                                        <div class="adm-row">
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="edit({{ $row['id'] }})">编辑</button>
                                            <button type="button" class="adm-btn adm-btn-sm adm-btn-danger" wire:confirm="确定删除该日历槽位吗？" wire:click="delete({{ $row['id'] }})" wire:loading.attr="disabled" @disabled(! $canWrite)>删除</button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div class="adm-card">
            <h2 class="adm-section-title">{{ $editingId > 0 ? '编辑日历槽位（按槽位键覆盖保存）' : '新增/更新日历槽位' }}</h2>
            <div class="adm-grid">
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-date">日期（YYYY-MM-DD）</label>
                    <input id="adm-wc-date" class="adm-input" type="date" wire:model="date" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-shift">班次代码</label>
                    <input id="adm-wc-shift" class="adm-input" type="text" wire:model="shiftCode" @disabled(! $canWrite) placeholder="day">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-start">开始时间（HH:MM，可选）</label>
                    <input id="adm-wc-start" class="adm-input" type="text" wire:model="startTime" @disabled(! $canWrite) placeholder="09:00">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-end">结束时间（HH:MM，可选）</label>
                    <input id="adm-wc-end" class="adm-input" type="text" wire:model="endTime" @disabled(! $canWrite) placeholder="18:00">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-hours">可用工时（0..24）</label>
                    <input id="adm-wc-hours" class="adm-input" type="text" wire:model="availableHours" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-form-dept">部门 ID（可选）</label>
                    <input id="adm-wc-form-dept" class="adm-input" type="text" wire:model="formDeptId" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-form-equipment">设备 ID（可选）</label>
                    <input id="adm-wc-form-equipment" class="adm-input" type="text" wire:model="formEquipmentId" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-wc-note">备注（可选，最多 255 字）</label>
                    <input id="adm-wc-note" class="adm-input" type="text" wire:model="note" @disabled(! $canWrite)>
                </div>
            </div>
            <div class="adm-row" style="margin-bottom: 12px;">
                <label class="adm-check">
                    <input type="checkbox" wire:model="isWorkday" @disabled(! $canWrite)>
                    该槽位为工作日
                </label>
            </div>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="save" wire:loading.attr="disabled" @disabled(! $canWrite)>保存日历槽位</button>
        </div>
    </div>
</x-filament-panels::page>
