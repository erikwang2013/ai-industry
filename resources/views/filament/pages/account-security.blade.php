<x-filament-panels::page>
    <div class="adm-stack">
        @if ($notice)
            <div class="adm-flash-ok">{{ $notice }}</div>
        @endif
        @if ($errorMessage)
            <div class="adm-flash-err">{{ $errorMessage }}</div>
        @endif
        @if (($policyRequired ?? false) && ! $status['enabled'])
            <div class="adm-flash-err">安全策略要求当前账号开启双因子认证（MFA）；在完成绑定并启用前，管理端其他页面与管理 API 将被限制。</div>
        @endif

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">
                    双因子认证（TOTP）
                    <span class="adm-badge {{ $status['enabled'] ? 'adm-badge-ok' : 'adm-badge-warn' }}">{{ $status['enabled'] ? '已开启' : '未开启' }}</span>
                </h2>
            </div>
            <div class="adm-hint">使用 Google Authenticator / 微软 Authenticator 等 TOTP 应用；开启后登录需输入 6 位动态码或一次性恢复码；剩余恢复码：{{ $status['recovery_codes_remaining'] }} 个。</div>
        </div>

        @if ($status['enabled'])
            <div class="adm-card">
                <h2 class="adm-section-title">关闭双因子认证</h2>
                <div class="adm-field">
                    <label class="adm-label" for="adm-mfa-password">当前登录密码</label>
                    <input id="adm-mfa-password" class="adm-input" type="password" wire:model="password" autocomplete="current-password">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-mfa-disable-code">动态码或恢复码</label>
                    <input id="adm-mfa-disable-code" class="adm-input" type="text" wire:model="code" inputmode="numeric" autocomplete="one-time-code" placeholder="6 位动态码或恢复码">
                </div>
                <button type="button" class="adm-btn adm-btn-danger" wire:click="disable" wire:loading.attr="disabled">确认关闭</button>
            </div>
        @elseif ($setup !== null)
            <div class="adm-card">
                <h2 class="adm-section-title">绑定认证器</h2>
                <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
                    <div>
                        <div class="adm-muted">手动录入密钥（base32）</div>
                        <div class="adm-code" style="word-break: break-all;">{{ $setup['secret'] ?? '' }}</div>
                    </div>
                    <div>
                        <div class="adm-muted">otpauth URI</div>
                        <div class="adm-code" style="word-break: break-all;">{{ $setup['otpauth_uri'] ?? '' }}</div>
                    </div>
                </div>
                <div class="adm-field" style="margin-top: 12px;">
                    <label class="adm-label">恢复码（仅显示一次，请离线保存）</label>
                    <div class="adm-code" style="word-break: break-all;">{{ implode('  ', $setup['recovery_codes'] ?? []) }}</div>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-mfa-enable-code">认证器动态码</label>
                    <input id="adm-mfa-enable-code" class="adm-input" type="text" wire:model="code" inputmode="numeric" autocomplete="one-time-code" placeholder="输入 6 位动态码">
                </div>
                <div class="adm-row" style="gap: 8px;">
                    <button type="button" class="adm-btn adm-btn-primary" wire:click="enable" wire:loading.attr="disabled">确认开启</button>
                    <button type="button" class="adm-btn" wire:click="cancelSetup" wire:loading.attr="disabled">取消</button>
                </div>
            </div>
        @else
            <div class="adm-card">
                <h2 class="adm-section-title">开启双因子认证</h2>
                <div class="adm-hint">将生成 TOTP 密钥、otpauth:// URI 与 8 个一次性恢复码；请使用认证器录入密钥并提交动态码完成确认。</div>
                <button type="button" class="adm-btn adm-btn-primary" style="margin-top: 12px;" wire:click="startSetup" wire:loading.attr="disabled">生成并开始绑定</button>
            </div>
        @endif

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">API 会话（最多保留最近设备）</h2>
                @if (count($sessions) > 1)
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="revokeOtherSessions" wire:loading.attr="disabled">撤销全部 API 会话</button>
                @endif
            </div>
            <div class="adm-hint">管理端浏览器会话请使用退出登录；此处管理 API/PWA 的 Sanctum 令牌会话，撤销后对应设备需重新登录。</div>
            @if ($sessions === [])
                <div class="adm-empty">暂无有效 API 会话。</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>会话名称</th>
                                <th>创建时间</th>
                                <th>最近使用</th>
                                <th>过期时间</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($sessions as $session)
                                <tr wire:key="admin-session-{{ $session['id'] }}">
                                    <td><span class="adm-code">{{ $session['name'] }}</span></td>
                                    <td>{{ $session['created_at'] ?? '-' }}</td>
                                    <td>{{ $session['last_used_at'] ?? '-' }}</td>
                                    <td>{{ $session['expires_at'] ?? '-' }}</td>
                                    <td>
                                        <button type="button" class="adm-btn adm-btn-sm" wire:click="revokeSession({{ $session['id'] }})" wire:loading.attr="disabled">撤销</button>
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
