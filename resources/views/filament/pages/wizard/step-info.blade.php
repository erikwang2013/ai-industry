<div class="adm-card">
    <h3 class="adm-section-title">{{ __('Step 1 · Tenant Information') }}</h3>
    <div class="adm-hint" style="margin-top: 0;">{{ __('Creates the tenant, initial tenant admin and BASE_TENANT_OWNER role. If the password is left blank, a one-time initial password is shown only once; save it now.') }}</div>

    <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
        <div class="adm-field">
            <label class="adm-label" for="wz-tenant-code">{{ __('Tenant Code') }} <span style="color: #b91c1c;">*</span></label>
            <input id="wz-tenant-code" class="adm-input" type="text" wire:model="info.tenant_code" placeholder="{{ __('Start with a letter, e.g. MOLD01') }}">
            @foreach ($stepErrors['tenant_code'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-name">{{ __('Tenant Name') }} <span style="color: #b91c1c;">*</span></label>
            <input id="wz-name" class="adm-input" type="text" wire:model="info.name">
            @foreach ($stepErrors['name'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-admin-name">{{ __('Admin Name') }} <span style="color: #b91c1c;">*</span></label>
            <input id="wz-admin-name" class="adm-input" type="text" wire:model="info.admin_name">
            @foreach ($stepErrors['admin_name'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-admin-username">{{ __('Admin Username') }}</label>
            <input id="wz-admin-username" class="adm-input" type="text" wire:model="info.admin_username">
            @foreach ($stepErrors['admin_username'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-admin-password">{{ __('Initial Admin Password (leave blank to auto-generate and show once)') }}</label>
            <input id="wz-admin-password" class="adm-input" type="password" wire:model="info.admin_password" autocomplete="new-password">
            @foreach ($stepErrors['admin_password'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-admin-mobile">{{ __('Admin Mobile') }}</label>
            <input id="wz-admin-mobile" class="adm-input" type="text" wire:model="info.admin_mobile">
            @foreach ($stepErrors['admin_mobile'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-admin-email">{{ __('Admin Email') }}</label>
            <input id="wz-admin-email" class="adm-input" type="email" wire:model="info.admin_email">
            @foreach ($stepErrors['admin_email'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-timezone">{{ __('Timezone') }}</label>
            <input id="wz-timezone" class="adm-input" type="text" wire:model="info.timezone" placeholder="Asia/Shanghai">
            @foreach ($stepErrors['timezone'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-locale">{{ __('Locale') }}</label>
            <input id="wz-locale" class="adm-input" type="text" wire:model="info.locale" placeholder="zh-CN">
            @foreach ($stepErrors['locale'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-data-region">{{ __('Data Region') }}</label>
            <input id="wz-data-region" class="adm-input" type="text" wire:model="info.data_region">
            @foreach ($stepErrors['data_region'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-contact-name">{{ __('Contact') }}</label>
            <input id="wz-contact-name" class="adm-input" type="text" wire:model="info.contact_name">
            @foreach ($stepErrors['contact_name'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-contact-phone">{{ __('Phone') }}</label>
            <input id="wz-contact-phone" class="adm-input" type="text" wire:model="info.contact_phone">
            @foreach ($stepErrors['contact_phone'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-contact-email">{{ __('Email') }}</label>
            <input id="wz-contact-email" class="adm-input" type="email" wire:model="info.contact_email">
            @foreach ($stepErrors['contact_email'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
    </div>

    @if (! $canCreate)
        <div class="adm-hint">{{ __('This account lacks admin:tenant:create permission and cannot create tenants.') }}</div>
    @endif

    <div class="adm-row" style="margin-top: 12px;">
        <button type="button" class="adm-btn adm-btn-primary" wire:click="provisionTenant" wire:loading.attr="disabled" @disabled(! $canCreate)>
            {{ __('Create Tenant and Continue') }}
        </button>
    </div>
</div>
