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
                <h2 class="adm-section-title" style="margin: 0;">往来单位（共 {{ $total }} 个）</h2>
                <div class="adm-row">
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="resetFilters">重置筛选</button>
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="newPartner">新增往来单位</button>
                </div>
            </div>
            <div class="adm-toolbar" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-type">类型</label>
                    <select id="adm-partner-type" class="adm-select" wire:model.live="filterType">
                        <option value="">全部</option>
                        <option value="supplier">supplier</option>
                        <option value="customer">customer</option>
                        <option value="partner">partner</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-status">状态</label>
                    <select id="adm-partner-status" class="adm-select" wire:model.live="filterStatus">
                        <option value="">全部</option>
                        <option value="enabled">enabled</option>
                        <option value="disabled">disabled</option>
                    </select>
                </div>
                <div class="adm-field" style="flex: 1 1 220px;">
                    <label class="adm-label" for="adm-partner-q">关键字</label>
                    <input id="adm-partner-q" class="adm-input" type="search" wire:model.live.debounce.300ms="filterQ" placeholder="编码 / 名称 / 联系人">
                </div>
            </div>
        </div>

        <div class="adm-card">
            @if ($rows === [])
                <div class="adm-empty">暂无往来单位。</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>编码</th>
                                <th>类型</th>
                                <th>名称</th>
                                <th>分类</th>
                                <th>联系人</th>
                                <th>电话</th>
                                <th>邮箱</th>
                                <th>状态</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="partner-{{ $row['id'] }}">
                                    <td><span class="adm-code">{{ $row['code'] ?? '' }}</span></td>
                                    <td>{{ $row['type'] ?? '' }}</td>
                                    <td>{{ $row['name'] ?? '' }}</td>
                                    <td>{{ $row['category'] ?? '-' }}</td>
                                    <td>{{ $row['contact_name'] ?? '-' }}</td>
                                    <td>{{ $row['contact_phone'] ?? '-' }}</td>
                                    <td>{{ $row['contact_email'] ?? '-' }}</td>
                                    <td>
                                        <span class="adm-badge {{ ($row['status'] ?? '') === 'enabled' ? 'adm-badge-ok' : 'adm-badge-muted' }}">{{ $row['status'] ?? '' }}</span>
                                    </td>
                                    <td>
                                        <div class="adm-row">
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="edit({{ $row['id'] }})">编辑</button>
                                            @if (($row['status'] ?? '') === 'enabled')
                                                <button type="button" class="adm-btn adm-btn-sm" wire:click="toggleStatus({{ $row['id'] }}, 'disabled')" wire:loading.attr="disabled" @disabled(! $canWrite)>停用</button>
                                            @else
                                                <button type="button" class="adm-btn adm-btn-sm" wire:click="toggleStatus({{ $row['id'] }}, 'enabled')" wire:loading.attr="disabled" @disabled(! $canWrite)>启用</button>
                                            @endif
                                            <button type="button" class="adm-btn adm-btn-sm adm-btn-danger" wire:confirm="确定删除该往来单位吗？" wire:click="delete({{ $row['id'] }})" wire:loading.attr="disabled" @disabled(! $canWrite)>删除</button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="adm-row adm-between" style="margin-top: 12px;">
                    <span class="adm-muted">第 {{ $page }} / {{ $totalPages }} 页</span>
                    <div class="adm-row">
                        <button type="button" class="adm-btn adm-btn-sm" wire:click="goPage({{ $page - 1 }})" @disabled($page <= 1)>上一页</button>
                        <button type="button" class="adm-btn adm-btn-sm" wire:click="goPage({{ $page + 1 }})" @disabled($page >= $totalPages)>下一页</button>
                    </div>
                </div>
            @endif
        </div>

        <div class="adm-card">
            <h2 class="adm-section-title">{{ $editingId > 0 ? '编辑往来单位' : '新增往来单位' }}</h2>
            <div class="adm-grid">
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-code">编码（创建后不可修改）</label>
                    <input id="adm-partner-code" class="adm-input" type="text" wire:model="formCode" @disabled($editingId > 0) placeholder="如 SUP001">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-form-type">类型</label>
                    <select id="adm-partner-form-type" class="adm-select" wire:model="formType" @disabled(! $canWrite)>
                        <option value="supplier">supplier</option>
                        <option value="customer">customer</option>
                        <option value="partner">partner</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-name">名称</label>
                    <input id="adm-partner-name" class="adm-input" type="text" wire:model="formName" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-category">分类（可选）</label>
                    <input id="adm-partner-category" class="adm-input" type="text" wire:model="formCategory" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-contact">联系人（可选）</label>
                    <input id="adm-partner-contact" class="adm-input" type="text" wire:model="formContactName" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-phone">联系电话（可选）</label>
                    <input id="adm-partner-phone" class="adm-input" type="text" wire:model="formContactPhone" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-email">联系邮箱（可选）</label>
                    <input id="adm-partner-email" class="adm-input" type="text" wire:model="formContactEmail" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-partner-form-status">状态</label>
                    <select id="adm-partner-form-status" class="adm-select" wire:model="formStatus" @disabled(! $canWrite)>
                        <option value="enabled">enabled</option>
                        <option value="disabled">disabled</option>
                    </select>
                </div>
            </div>
            <div class="adm-hint">列表与回填中的电话/邮箱已按字段脱敏规则处理；编辑时保持脱敏值不变则保留原值，重新填写后才会覆盖。</div>
            <button type="button" class="adm-btn adm-btn-primary" style="margin-top: 10px;" wire:click="save" wire:loading.attr="disabled" @disabled(! $canWrite)>保存往来单位</button>
        </div>
    </div>
</x-filament-panels::page>
