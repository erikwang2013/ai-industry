<div class="adm-card">
    <h3 class="adm-section-title">{{ __('Step 4 · Pack Options') }}</h3>
    <div class="adm-hint" style="margin-top: 0;">{{ __('Parameters are written to the current tenant configuration and audited. Use the llm.providers structure for LLM keys; values are masked on read-back. This step can be skipped.') }}</div>

    <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
        <div class="adm-field">
            <label class="adm-label" for="wz-params-timezone">{{ __('Tenant Timezone') }}</label>
            <input id="wz-params-timezone" class="adm-input" type="text" wire:model="paramsTimezone">
            @foreach ($stepErrors['timezone'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
        <div class="adm-field">
            <label class="adm-label" for="wz-params-json">{{ __('Extra Parameters (JSON object)') }}</label>
            <textarea id="wz-params-json" class="adm-textarea" rows="8" wire:model="paramsJson"></textarea>
            @php
                $paramsExample = '{"config":{"threshold.scan_interval_min":15},"attachment":{"max_mb":30,"max_count":5}}';
            @endphp
            <div class="adm-hint">{{ __('Supports config / coding_prefixes / attachment / notification_channels / retention / llm_redaction / approvers / approval_routes. Example:') }} <code>{{ $paramsExample }}</code></div>
            @foreach ($stepErrors['params'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
            @foreach ($stepErrors['payload'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
            @foreach ($stepErrors['config'] ?? [] as $message)<div class="adm-error">{{ $message }}</div>@endforeach
        </div>
    </div>

    @if ($appliedParams !== [])
        <div class="adm-flash-ok" style="margin-top: 10px;">{{ __('Applied parameters: ') }}{{ implode(', ', $appliedParams) }}</div>
    @endif

    @if (is_array($paramsEffective))
        @php
            $effectiveConfig = is_array($paramsEffective['config'] ?? null) ? $paramsEffective['config'] : [];
            $effectiveDefaults = is_array($paramsEffective['defaults'] ?? null) ? $paramsEffective['defaults'] : [];
        @endphp
        <div class="adm-card" style="margin-top: 12px;">
            <strong>{{ __('Current Effective Configuration Summary') }}</strong>
            <div class="adm-grid" style="margin-top: 8px;">
                <div><div class="adm-muted">{{ __('Timezone') }}</div><div>{{ $paramsEffective['timezone'] ?? '-' }}</div></div>
                <div><div class="adm-muted">{{ __('Code Prefix') }}</div><div class="adm-code">{{ json_encode($paramsEffective['coding_prefixes'] ?? [], JSON_UNESCAPED_UNICODE) }}</div></div>
                <div><div class="adm-muted">{{ __('Attachment Limits') }}</div><div class="adm-code">{{ json_encode($paramsEffective['attachment'] ?? [], JSON_UNESCAPED_UNICODE) }}</div></div>
                <div><div class="adm-muted">{{ __('Notification Channel') }}</div><div>{{ is_array($paramsEffective['notification_channels'] ?? null) ? implode(', ', array_map('strval', $paramsEffective['notification_channels'])) : '-' }}</div></div>
                <div><div class="adm-muted">{{ __('Retention (days)') }}</div><div class="adm-code">{{ json_encode($paramsEffective['retention'] ?? [], JSON_UNESCAPED_UNICODE) }}</div></div>
                <div><div class="adm-muted">{{ __('Default Threshold') }}</div><div>{{ __('Attachments') }} {{ $effectiveDefaults['attachment_max_mb'] ?? '-' }} {{ __('MB / scan') }} {{ $effectiveDefaults['scan_interval_min'] ?? '-' }} {{ __('minutes') }}</div></div>
                <div><div class="adm-muted">{{ __('Written to config key') }}</div><div class="adm-code">{{ implode(', ', array_map('strval', array_keys($effectiveConfig))) ?: '-' }}</div></div>
            </div>
        </div>
    @endif

    <div class="adm-row" style="margin-top: 14px;">
        <button type="button" class="adm-btn" wire:click="saveParams" wire:loading.attr="disabled" @disabled(! $canInstall)>{{ __('Save Parameters') }}</button>
        <button type="button" class="adm-btn adm-btn-primary" wire:click="goToConfirm" wire:loading.attr="disabled">
            {{ __('Next: Confirm installation (step 5)') }}
        </button>
    </div>
</div>
