<x-filament-panels::page.simple heading="管理后台" subheading="使用平台或租户账号登录">
    <form wire:submit="authenticate" class="adm-login-card">
        <div class="adm-field">
            <label class="adm-label" for="adm-tenant-code">租户编码（可选）</label>
            <input
                id="adm-tenant-code"
                class="adm-input"
                type="text"
                wire:model="data.tenant_code"
                autocomplete="organization"
                placeholder="例如 DEMO；用户名跨租户重名时必填"
            >
            @error('data.tenant_code')
                <div class="adm-error">{{ $message }}</div>
            @enderror
        </div>

        <div class="adm-field">
            <label class="adm-label" for="adm-username">用户名</label>
            <input
                id="adm-username"
                class="adm-input"
                type="text"
                wire:model="data.username"
                autocomplete="username"
                autofocus
                required
            >
            @error('data.username')
                <div class="adm-error">{{ $message }}</div>
            @enderror
        </div>

        <div class="adm-field">
            <label class="adm-label" for="adm-password">密码</label>
            <input
                id="adm-password"
                class="adm-input"
                type="password"
                wire:model="data.password"
                autocomplete="current-password"
                required
            >
            @error('data.password')
                <div class="adm-error">{{ $message }}</div>
            @enderror
        </div>

        <div class="adm-field">
            <label class="adm-label" for="adm-mfa-code">MFA 验证码（已开启双因子认证时填写）</label>
            <input
                id="adm-mfa-code"
                class="adm-input"
                type="text"
                inputmode="numeric"
                wire:model="data.mfa_code"
                autocomplete="one-time-code"
                placeholder="6 位动态码或恢复码，未开启可留空"
            >
            @error('data.mfa_code')
                <div class="adm-error">{{ $message }}</div>
            @enderror
        </div>

        <button type="submit" class="adm-btn adm-btn-primary adm-btn-block" wire:loading.attr="disabled">
            <span wire:loading.remove wire:target="authenticate">登录</span>
            <span wire:loading wire:target="authenticate">登录中…</span>
        </button>

        <p class="adm-hint">登录、登出与失败尝试均写入审计日志（B12）；连续失败 5 次将锁定账号 30 分钟。</p>
    </form>
</x-filament-panels::page.simple>
