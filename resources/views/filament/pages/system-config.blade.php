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
                <h2 class="adm-section-title" style="margin: 0;">系统参数（共 {{ $total }} 条，最多显示前 100 条）</h2>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="resetFilters">重置筛选</button>
            </div>
            <div class="adm-toolbar" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-cfg-prefix">键前缀</label>
                    <input id="adm-cfg-prefix" class="adm-input" type="text" wire:model.live.debounce.300ms="prefix" placeholder="如 threshold">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-cfg-scope">作用域</label>
                    <select id="adm-cfg-scope" class="adm-select" wire:model.live="scope">
                        <option value="">全部</option>
                        <option value="tenant">tenant</option>
                        <option value="pack">pack</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-cfg-pack">行业包</label>
                    <input id="adm-cfg-pack" class="adm-input" type="text" wire:model.live.debounce.300ms="packId" placeholder="pack_id">
                </div>
            </div>

            @if ($rows === [])
                <div class="adm-empty">暂无符合条件的系统参数。</div>
            @else
                <div class="adm-table-wrap" style="margin-top: 12px;">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>参数键</th>
                                <th>作用域 / 包</th>
                                <th>值（脱敏）</th>
                                <th>版本</th>
                                <th>说明</th>
                                <th>生效时间</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="cfg-{{ $row['id'] }}">
                                    <td><span class="adm-code">{{ $row['key'] }}</span></td>
                                    <td>{{ $row['scope'] }}{{ $row['pack_id'] ? ' / '.$row['pack_id'] : '' }}</td>
                                    <td style="max-width: 320px; word-break: break-word;">{{ $row['value'] }}</td>
                                    <td>v{{ $row['version'] }}</td>
                                    <td>{{ $row['description'] ?? '-' }}</td>
                                    <td>{{ $row['effective_at'] ?? '-' }}</td>
                                    <td>
                                        @if ($row['is_llm'])
                                            <span class="adm-badge adm-badge-muted">LLM 配置只读</span>
                                        @else
                                            <button type="button" class="adm-btn adm-btn-sm" wire:click="selectRow({{ $row['id'] }})">编辑</button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">{{ $editingId !== null ? '编辑系统参数' : '新增系统参数' }}</h2>
                @if ($editingId !== null)
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="newConfig">转为新增</button>
                @endif
            </div>

            <div class="adm-grid" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-cfg-key">参数键</label>
                    <input id="adm-cfg-key" class="adm-input" type="text" wire:model="editKey" @disabled($editingId !== null) placeholder="threshold.purchase_remind_days">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-cfg-edit-scope">作用域</label>
                    <select id="adm-cfg-edit-scope" class="adm-select" wire:model="editScope" @disabled($editingId !== null || ! $canWrite)>
                        <option value="tenant">tenant</option>
                        <option value="pack">pack</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-cfg-edit-pack">行业包（pack 作用域必填）</label>
                    <input id="adm-cfg-edit-pack" class="adm-input" type="text" wire:model="editPackId" @disabled($editingId !== null || ! $canWrite)>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-cfg-edit-effective">生效时间（可选，Y-m-d H:i:s）</label>
                    <input id="adm-cfg-edit-effective" class="adm-input" type="text" wire:model="editEffectiveAt" @disabled(! $canWrite) placeholder="留空立即生效">
                </div>
            </div>
            <div class="adm-field">
                <label class="adm-label" for="adm-cfg-value">参数值（JSON）</label>
                <textarea id="adm-cfg-value" class="adm-textarea adm-code" wire:model="editValue" @disabled(! $canWrite) placeholder='例如：15 或 {"prefix":"M","sequence_length":4}'></textarea>
                <div class="adm-hint">敏感字段在回填时已替换为 [REDACTED]，保存前需重新填写完整新值。llm.* 键请通过 LLM 配置接口管理。</div>
            </div>
            <div class="adm-field">
                <label class="adm-label" for="adm-cfg-desc">说明（可选）</label>
                <input id="adm-cfg-desc" class="adm-input" type="text" wire:model="editDescription" @disabled(! $canWrite)>
            </div>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="save" wire:loading.attr="disabled" @disabled(! $canWrite)>保存参数</button>
        </div>

        <div class="adm-card">
            <h2 class="adm-section-title">LLM 配置（只读，由 LLM 配置接口管理）</h2>
            @if (! is_array($llm))
                <div class="adm-muted">无法读取 LLM 配置摘要。</div>
            @else
                <div class="adm-grid">
                    <div><div class="adm-muted">默认 Provider</div><div>{{ $llm['default_provider'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">超时秒数</div><div>{{ $llm['defaults']['timeout_seconds'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">最大 Tokens</div><div>{{ $llm['defaults']['max_tokens'] ?? '-' }}</div></div>
                </div>
                @php $providers = is_array($llm['providers'] ?? null) ? $llm['providers'] : []; @endphp
                @if ($providers === [])
                    <div class="adm-hint">尚未配置租户级 LLM Provider。</div>
                @else
                    <div class="adm-table-wrap" style="margin-top: 10px;">
                        <table class="adm-table">
                            <thead><tr><th>Provider</th><th>协议</th><th>Base URL</th><th>模型</th><th>启用</th><th>API Key</th></tr></thead>
                            <tbody>
                                @foreach ($providers as $id => $provider)
                                    <tr>
                                        <td><span class="adm-code">{{ $id }}</span>@if ($provider['is_custom'] ?? false) <span class="adm-badge adm-badge-muted">自定义</span>@endif</td>
                                        <td>{{ $provider['protocol'] ?? '-' }}</td>
                                        <td>{{ $provider['base_url'] ?? '-' }}</td>
                                        <td>{{ $provider['model'] ?? '-' }}</td>
                                        <td>{{ ($provider['enabled'] ?? false) ? '是' : '否' }}</td>
                                        <td>{{ ($provider['has_api_key'] ?? false) ? ($provider['api_key_masked'] ?? '****') : '未配置' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <div class="adm-hint">更新 LLM 配置请使用 PUT /api/v1/admin/llm/config（密钥不会在后台明文展示）。</div>
            @endif
        </div>
    </div>
</x-filament-panels::page>
