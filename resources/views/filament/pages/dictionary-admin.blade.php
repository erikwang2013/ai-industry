<x-filament-panels::page>
    <div class="adm-stack">
        @if ($notice)
            <div class="adm-flash-ok">{{ $notice }}</div>
        @endif
        @if ($errorMessage)
            <div class="adm-flash-err">{{ $errorMessage }}</div>
        @endif

        <div class="adm-card">
            <div class="adm-toolbar">
                <div class="adm-field" style="flex: 1 1 240px;">
                    <label class="adm-label" for="adm-dict-code">字典编码</label>
                    <input id="adm-dict-code" class="adm-input" type="text" wire:model.live.debounce.300ms="dictCode" placeholder="如 mold_status">
                </div>
                <label class="adm-check" style="margin-bottom: 4px;">
                    <input type="checkbox" wire:model.live="includeDisabled">
                    包含已停用项
                </label>
            </div>
            <div class="adm-hint">字典项来自 base / pack 时不可删除，只能停用；被引用的字典项同样不可删除。</div>
        </div>

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">字典项（{{ count($items) }}）</h2>
                @if (trim($dictCode) !== '')
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="newItem">新增字典项</button>
                @endif
            </div>

            @if (trim($dictCode) === '')
                <div class="adm-empty">请输入字典编码后查看字典项。</div>
            @elseif ($items === [])
                <div class="adm-empty">该字典暂无字典项。</div>
            @else
                <div class="adm-table-wrap" style="margin-top: 12px;">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>项编码</th>
                                <th>显示名</th>
                                <th>排序</th>
                                <th>状态</th>
                                <th>来源</th>
                                <th>行业包</th>
                                <th>引用数</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($items as $item)
                                <tr wire:key="dict-item-{{ $item['id'] }}">
                                    <td><span class="adm-code">{{ $item['item_code'] }}</span></td>
                                    <td>{{ $item['item_label'] }}</td>
                                    <td>{{ $item['sort'] }}</td>
                                    <td>
                                        <span class="adm-badge {{ $item['status'] === 'enabled' ? 'adm-badge-ok' : 'adm-badge-muted' }}">{{ $item['status'] }}</span>
                                    </td>
                                    <td>{{ $item['source'] }}</td>
                                    <td>{{ $item['pack_id'] ?? '-' }}</td>
                                    <td>{{ $item['referenced_count'] }}</td>
                                    <td>
                                        <div class="adm-row">
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="editItem('{{ $item['item_code'] }}')">编辑</button>
                                            @if ($item['status'] === 'enabled')
                                                <button type="button" class="adm-btn adm-btn-sm" wire:click="disableItem('{{ $item['item_code'] }}')" wire:loading.attr="disabled" @disabled(! $canWrite)>停用</button>
                                            @endif
                                            <button type="button" class="adm-btn adm-btn-sm adm-btn-danger" wire:confirm="确定删除该字典项吗？" wire:click="deleteItem('{{ $item['item_code'] }}')" wire:loading.attr="disabled" @disabled(! $canWrite)>删除</button>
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
            <h2 class="adm-section-title">{{ $editingExisting ? '编辑字典项：'.$originalCode : '新增字典项' }}</h2>
            <div class="adm-grid">
                <div class="adm-field">
                    <label class="adm-label" for="adm-dict-item-code">项编码</label>
                    <input id="adm-dict-item-code" class="adm-input" type="text" wire:model="editItemCode" @disabled($editingExisting) placeholder="如 designing">
                    <div class="adm-hint">1..64 位字母/数字/._-，首位可为字母或数字。</div>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-dict-item-label">显示名</label>
                    <input id="adm-dict-item-label" class="adm-input" type="text" wire:model="editItemLabel" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-dict-item-sort">排序</label>
                    <input id="adm-dict-item-sort" class="adm-input" type="text" wire:model="editSort" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-dict-item-status">状态</label>
                    <select id="adm-dict-item-status" class="adm-select" wire:model="editStatus" @disabled(! $canWrite)>
                        <option value="enabled">enabled</option>
                        <option value="disabled">disabled</option>
                    </select>
                </div>
            </div>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="saveItem" wire:loading.attr="disabled" @disabled(! $canWrite || trim($dictCode) === '')>保存字典项</button>
        </div>
    </div>
</x-filament-panels::page>
