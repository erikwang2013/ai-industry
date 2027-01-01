<div class="adm-card">
    <h3 class="adm-section-title">{{ __('Step 5 · Confirm Installation') }}</h3>
    <div class="adm-hint" style="margin-top: 0;">{{ __('Confirming creates and asynchronously runs the installation operation and audits it; the same idempotency key replays the existing operation.') }}</div>

    <div class="adm-grid" style="margin-top: 12px;">
        <div><div class="adm-muted">{{ __('Tenant') }}</div><div>{{ $tenant['name'] ?? '' }}({{ $tenant['tenant_code'] ?? '' }})</div></div>
        <div><div class="adm-muted">{{ __('Tenant Status') }}</div><div>{{ $tenant['status'] ?? '' }}</div></div>
        <div><div class="adm-muted">{{ __('Industry Pack') }}</div><div>{{ $packId }} v{{ $packVersion }}</div></div>
        <div><div class="adm-muted">{{ __('Parameter Key') }}</div><div class="adm-code">{{ implode(', ', array_map('strval', array_keys($installParams))) ?: __('None') }}</div></div>
    </div>

    <div class="adm-field" style="margin-top: 12px;">
        <label class="adm-label" for="wz-idempotency-key">{{ __('Idempotency Key') }}</label>
        <input id="wz-idempotency-key" class="adm-input adm-code" type="text" wire:model="idempotencyKey">
        @foreach ($stepErrors['idempotency_key'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        @foreach ($stepErrors['pack_id'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        @foreach ($stepErrors['params'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        <div class="adm-hint">{{ __('View async job progress in the next step (step 6); refresh manually or wait for polling.') }}</div>
    </div>

    <div class="adm-row" style="margin-top: 14px;">
        <button type="button" class="adm-btn adm-btn-primary" wire:click="confirmInstall" wire:loading.attr="disabled" @disabled(! $canInstall)>
            {{ __('Confirm Installation and Dispatch Job') }}
        </button>
    </div>
</div>
