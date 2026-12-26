<div class="adm-card">
    <h3 class="adm-section-title">INIT1 租户基本信息</h3>
    <div class="adm-hint" style="margin-top: 0;">创建租户、初始租户管理员与 BASE_TENANT_OWNER 角色。管理员初始密码不会回显。</div>

    @if (! empty($provisioned))
        <div class="adm-flash-ok" style="margin-top: 10px;">
            已创建租户 {{ $provisioned['tenant_code'] }}，管理员账号 {{ $provisioned['admin_username'] }}（角色 {{ $provisioned['admin_role'] }}）。
        </div>
    @endif

    <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
        <div class="adm-field">
            <label class="adm-label" for="wz-tenant-code">租户编码 <span style="color: #b91c1c;">*</span></label>
            <input id="wz-tenant-code" class="adm-input" type="text" wire:model="info.tenant_code" placeholder="字母开头，如 MOLD01">
            @foreach ($stepErrors['tenant_code'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-name">租户名称 <span style="color: #b91c1c;">*</span></label>
            <input id="wz-name" class="adm-input" type="text" wire:model="info.name">
            @foreach ($stepErrors['name'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-admin-name">管理员姓名 <span style="color: #b91c1c;">*</span></label>
            <input id="wz-admin-name" class="adm-input" type="text" wire:model="info.admin_name">
            @foreach ($stepErrors['admin_name'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-admin-username">管理员账号</label>
            <input id="wz-admin-username" class="adm-input" type="text" wire:model="info.admin_username">
            @foreach ($stepErrors['admin_username'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-admin-password">管理员初始密码（留空自动生成）</label>
            <input id="wz-admin-password" class="adm-input" type="password" wire:model="info.admin_password" autocomplete="new-password">
            @foreach ($stepErrors['admin_password'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-admin-mobile">管理员手机</label>
            <input id="wz-admin-mobile" class="adm-input" type="text" wire:model="info.admin_mobile">
            @foreach ($stepErrors['admin_mobile'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-admin-email">管理员邮箱</label>
            <input id="wz-admin-email" class="adm-input" type="email" wire:model="info.admin_email">
            @foreach ($stepErrors['admin_email'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-timezone">时区</label>
            <input id="wz-timezone" class="adm-input" type="text" wire:model="info.timezone" placeholder="Asia/Shanghai">
            @foreach ($stepErrors['timezone'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-locale">语言区域</label>
            <input id="wz-locale" class="adm-input" type="text" wire:model="info.locale" placeholder="zh-CN">
            @foreach ($stepErrors['locale'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-data-region">数据区域</label>
            <input id="wz-data-region" class="adm-input" type="text" wire:model="info.data_region">
            @foreach ($stepErrors['data_region'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-contact-name">联系人</label>
            <input id="wz-contact-name" class="adm-input" type="text" wire:model="info.contact_name">
            @foreach ($stepErrors['contact_name'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-contact-phone">联系电话</label>
            <input id="wz-contact-phone" class="adm-input" type="text" wire:model="info.contact_phone">
            @foreach ($stepErrors['contact_phone'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-contact-email">联系邮箱</label>
            <input id="wz-contact-email" class="adm-input" type="email" wire:model="info.contact_email">
            @foreach ($stepErrors['contact_email'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
    </div>

    @if (! $canCreate)
        <div class="adm-hint">当前账号没有 admin:tenant:create 权限，无法创建租户。</div>
    @endif

    <div class="adm-row" style="margin-top: 12px;">
        <button type="button" class="adm-btn adm-btn-primary" wire:click="provisionTenant" wire:loading.attr="disabled" @disabled(! $canCreate)>
            创建租户并进入 INIT2
        </button>
    </div>
</div>
