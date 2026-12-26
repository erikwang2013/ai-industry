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
                <h2 class="adm-section-title" style="margin: 0;">通知模板（{{ count($rows) }} 条）</h2>
                <div class="adm-row">
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="resetFilters">重置筛选</button>
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="newTemplate">新增模板</button>
                </div>
            </div>
            <div class="adm-toolbar" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-code">模板编码</label>
                    <input id="adm-tpl-code" class="adm-input" type="search" wire:model.live.debounce.300ms="filterCode">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-channel">渠道</label>
                    <select id="adm-tpl-channel" class="adm-select" wire:model.live="filterChannel">
                        <option value="">全部</option>
                        @foreach ($channels as $channel)
                            <option value="{{ $channel }}">{{ $channel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-enabled">启用状态</label>
                    <select id="adm-tpl-enabled" class="adm-select" wire:model.live="filterEnabled">
                        <option value="">全部</option>
                        <option value="1">已启用</option>
                        <option value="0">已停用</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-pack">行业包</label>
                    <input id="adm-tpl-pack" class="adm-input" type="text" wire:model.live.debounce.300ms="filterPackId">
                </div>
            </div>
        </div>

        <div class="adm-card">
            @if ($rows === [])
                <div class="adm-empty">暂无通知模板。</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>模板编码</th>
                                <th>渠道</th>
                                <th>版本</th>
                                <th>标题模板</th>
                                <th>行业包</th>
                                <th>状态</th>
                                <th>更新时间</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="tpl-{{ $row['id'] }}">
                                    <td><span class="adm-code">{{ $row['template_code'] }}</span></td>
                                    <td>{{ $row['channel'] }}</td>
                                    <td>v{{ $row['version'] }}</td>
                                    <td>{{ $row['title_template'] }}</td>
                                    <td>{{ $row['pack_id'] ?? '-' }}</td>
                                    <td>
                                        <span class="adm-badge {{ $row['enabled'] ? 'adm-badge-ok' : 'adm-badge-muted' }}">{{ $row['enabled'] ? 'enabled' : 'disabled' }}</span>
                                    </td>
                                    <td>{{ $row['updated_at'] ?? '-' }}</td>
                                    <td>
                                        <div class="adm-row">
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="edit({{ $row['id'] }})">编辑</button>
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="toggle({{ $row['id'] }})" wire:loading.attr="disabled" @disabled(! $canWrite)>{{ $row['enabled'] ? '停用' : '启用' }}</button>
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="sendTest('{{ $row['template_code'] }}')" wire:loading.attr="disabled" @disabled(! $canWrite)>测试发送</button>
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
            <h2 class="adm-section-title">{{ $editingId > 0 ? '编辑通知模板（保存将生成新版本）' : '新增通知模板' }}</h2>
            <div class="adm-grid">
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-form-code">模板编码</label>
                    <input id="adm-tpl-form-code" class="adm-input" type="text" wire:model="formCode" @disabled($editingId > 0 || ! $canWrite) placeholder="如 order.approved">
                    @foreach ($formErrors['template_code'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-form-channel">渠道</label>
                    <select id="adm-tpl-form-channel" class="adm-select" wire:model="formChannel" @disabled($editingId > 0 || ! $canWrite)>
                        @foreach ($channels as $channel)
                            <option value="{{ $channel }}">{{ $channel }}</option>
                        @endforeach
                    </select>
                    @foreach ($formErrors['channel'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-form-pack">行业包（可选）</label>
                    <input id="adm-tpl-form-pack" class="adm-input" type="text" wire:model="formPackId" @disabled(! $canWrite)>
                    @foreach ($formErrors['pack_id'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-form-enabled">默认启用</label>
                    <label class="adm-check">
                        <input id="adm-tpl-form-enabled" type="checkbox" wire:model="formEnabled" @disabled(! $canWrite)>
                        enabled
                    </label>
                </div>
            </div>
            <div class="adm-field">
                <label class="adm-label" for="adm-tpl-form-title">标题模板</label>
                <input id="adm-tpl-form-title" class="adm-input" type="text" wire:model="formTitle" @disabled(! $canWrite) placeholder="如 审批通过：双大括号 order_no">
                @foreach ($formErrors['title_template'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
            </div>
            <div class="adm-field">
                <label class="adm-label" for="adm-tpl-form-body">正文模板</label>
                <textarea id="adm-tpl-form-body" class="adm-textarea" wire:model="formBody" @disabled(! $canWrite) placeholder="使用双大括号 variable 占位符"></textarea>
                @foreach ($formErrors['body_template'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
            </div>
            <div class="adm-field">
                <label class="adm-label" for="adm-tpl-form-schema">变量定义（JSON 对象）</label>
                <textarea id="adm-tpl-form-schema" class="adm-textarea adm-code" wire:model="formSchema" @disabled(! $canWrite) placeholder='{"order_no":{"type":"string","required":true}}'></textarea>
                @foreach ($formErrors['variables_schema'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
            </div>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="save" wire:loading.attr="disabled" @disabled(! $canWrite)>保存通知模板</button>
        </div>

        <div class="adm-card">
            <h2 class="adm-section-title">测试发送</h2>
            <div class="adm-grid">
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-test-code">模板编码</label>
                    <input id="adm-tpl-test-code" class="adm-input" type="text" wire:model="testCode" @disabled(! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-tpl-test-channel">测试渠道（inapp 固定发送，非 inapp 追加）</label>
                    <select id="adm-tpl-test-channel" class="adm-select" wire:model="testChannel" @disabled(! $canWrite)>
                        @foreach ($channels as $channel)
                            <option value="{{ $channel }}">{{ $channel }}</option>
                        @endforeach
                    </select>
                    @foreach ($formErrors['channel'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
                </div>
            </div>
            <div class="adm-field">
                <label class="adm-label" for="adm-tpl-test-vars">测试变量（JSON 对象，可选）</label>
                <textarea id="adm-tpl-test-vars" class="adm-textarea adm-code" wire:model="testVars" @disabled(! $canWrite) placeholder='{"title":"测试标题"}'></textarea>
                @foreach ($formErrors['vars'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
            </div>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="sendTest" wire:loading.attr="disabled" @disabled(! $canWrite)>发送测试通知</button>
            <div class="adm-hint">测试通知会写入当前租户的 NotificationOutbox 并记录 B12 审计 notification_template.test；变量值不会出现在审计或页面结果中。</div>

            @if (is_array($testResult))
                <div class="adm-card" style="margin-top: 12px;">
                    <div class="adm-grid">
                        <div><div class="adm-muted">模板编码</div><div class="adm-code">{{ $testResult['template_code'] ?? '' }}</div></div>
                        <div><div class="adm-muted">渠道</div><div>{{ implode(', ', is_array($testResult['channels'] ?? null) ? $testResult['channels'] : []) }}</div></div>
                        <div><div class="adm-muted">Outbox ID</div><div>{{ implode(', ', array_map('strval', is_array($testResult['outbox_ids'] ?? null) ? $testResult['outbox_ids'] : [])) ?: '-' }}</div></div>
                        <div><div class="adm-muted">通知条数</div><div>{{ is_array($testResult['notifications'] ?? null) ? count($testResult['notifications']) : 0 }}</div></div>
                    </div>
                    @php $testErrors = is_array($testResult['errors'] ?? null) ? $testResult['errors'] : []; @endphp
                    @foreach ($testErrors as $testError)
                        <div class="adm-error">{{ is_array($testError) ? ($testError['code'] ?? '').': '.($testError['message'] ?? '') : (string) $testError }}</div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
</x-filament-panels::page>
