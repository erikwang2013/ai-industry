<div class="adm-card">
    <h3 class="adm-section-title">{{ __('Step 9 · Activation & Startup Report') }}</h3>
    <div class="adm-hint" style="margin-top: 0;">{{ __('Health self-check runs again before activation; on failure the tenant/binding status is not switched. The startup report aggregates tenant, pack, binding, installation, health check and masked parameters.') }}</div>

    <div class="adm-grid" style="margin-top: 12px;">
        <div><div class="adm-muted">{{ __('Current Tenant Status') }}</div><div>{{ $tenant['status'] ?? '-' }}</div></div>
        <div><div class="adm-muted">{{ __('Current Pack') }}</div><div>{{ $tenant['current_pack_id'] ?? '-' }} v{{ $tenant['current_pack_version'] ?? '-' }}</div></div>
        @if (is_array($activation))
            <div><div class="adm-muted">{{ __('Activation Result') }}</div><div>{{ ($activation['activated'] ?? false) ? __('Activated') : __('Not activated') }}({{ ($activation['idempotent'] ?? false) ? __('Idempotent') : __('First') }})</div></div>
            <div><div class="adm-muted">{{ __('Activated At') }}</div><div>{{ $activation['activated_at'] ?? '-' }}</div></div>
        @endif
    </div>

    <div class="adm-row" style="margin-top: 12px;">
        <button type="button" class="adm-btn adm-btn-primary" wire:click="activateTenant" wire:loading.attr="disabled" @disabled(! $canInstall)>
            {{ ($tenant['status'] ?? '') === 'active' ? __('Reactivate (idempotent)') : __('Activate Tenant') }}
        </button>
        <button type="button" class="adm-btn" wire:click="loadBootstrap" wire:loading.attr="disabled" @disabled(! $canRead)>{{ __('Refresh Startup Report') }}</button>
    </div>

    @if (is_array($bootstrap))
        @php
            $bTenant = is_array($bootstrap['tenant'] ?? null) ? $bootstrap['tenant'] : [];
            $bPack = is_array($bootstrap['pack'] ?? null) ? $bootstrap['pack'] : [];
            $bBinding = is_array($bootstrap['binding'] ?? null) ? $bootstrap['binding'] : [];
            $bOperation = is_array($bootstrap['operation'] ?? null) ? $bootstrap['operation'] : [];
            $bHealth = is_array($bootstrap['health'] ?? null) ? $bootstrap['health'] : [];
            $bActivation = is_array($bootstrap['activation'] ?? null) ? $bootstrap['activation'] : [];
            $bParams = is_array($bootstrap['params'] ?? null) ? $bootstrap['params'] : [];
            $bLlm = is_array($bParams['llm'] ?? null) ? $bParams['llm'] : [];
            $bProviders = is_array($bLlm['providers'] ?? null) ? $bLlm['providers'] : [];
            $bPackResources = is_array($bPack['resources'] ?? null) ? $bPack['resources'] : [];
            $bConfig = is_array($bParams['config'] ?? null) ? $bParams['config'] : [];
            $bHealthErrors = is_array($bHealth['errors'] ?? null) ? $bHealth['errors'] : [];
        @endphp

        <div class="adm-card" style="margin-top: 14px;">
            <strong>{{ __('Startup Report') }}</strong>
            <div class="adm-hint">{{ __('Generated at: ') }}{{ $bootstrap['generated_at'] ?? '-' }}</div>

            <div class="adm-grid" style="margin-top: 10px;">
                <div><div class="adm-muted">{{ __('Tenant') }}</div><div>{{ $bTenant['name'] ?? '-' }}({{ $bTenant['tenant_code'] ?? '-' }})</div><div class="adm-hint" style="margin-top: 0;">{{ __('Status') }} {{ $bTenant['status'] ?? '-' }} {{ __('· Timezone') }} {{ $bTenant['timezone'] ?? '-' }}</div></div>
                <div><div class="adm-muted">{{ __('Industry Pack') }}</div><div>{{ $bPack['pack_id'] ?? '-' }} v{{ $bPack['version'] ?? '-' }} · {{ $bPack['name'] ?? '' }}</div><div class="adm-hint" style="margin-top: 0;">{{ __('Main Entity') }} {{ $bPack['main_entity'] ?? '-' }} {{ __('· Tables') }} {{ $bPackResources['tables'] ?? 0 }} {{ __('/ Roles') }} {{ $bPackResources['roles'] ?? 0 }} {{ __('/ Forms') }} {{ $bPackResources['forms'] ?? 0 }} {{ __('/ Automations') }} {{ $bPackResources['automations'] ?? 0 }}</div></div>
                <div><div class="adm-muted">{{ __('Binding') }}</div><div>{{ $bBinding['pack_id'] ?? '-' }} v{{ $bBinding['pack_version'] ?? '-' }} · {{ $bBinding['binding_status'] ?? '-' }}</div><div class="adm-hint" style="margin-top: 0;">schema {{ $bBinding['schema_name'] ?? '-' }} {{ __('· Config key') }} {{ is_array($bBinding['config_keys'] ?? null) ? implode(', ', array_map('strval', $bBinding['config_keys'])) : '-' }}</div></div>
                <div><div class="adm-muted">{{ __('Installation Operation') }}</div><div>{{ $bOperation !== [] ? '#'.($bOperation['id'] ?? '-').' '.($bOperation['status'] ?? '-') : __('None') }}</div></div>
                <div><div class="adm-muted">{{ __('Health Check') }}</div><div>{{ ($bHealth['ok'] ?? false) ? __('Passed') : __('Not Passed') }}{{ __('(issues') }} {{ count($bHealthErrors) }})</div></div>
                <div><div class="adm-muted">{{ __('Activate') }}</div><div>{{ ($bActivation['activated'] ?? false) ? __('Activated') : __('Not activated') }} · {{ $bActivation['tenant_status'] ?? '-' }}</div><div class="adm-hint" style="margin-top: 0;">{{ $bActivation['activated_at'] ?? '-' }}</div></div>
                <div><div class="adm-muted">{{ __('Parameters') }}</div><div>{{ __('Timezone') }} {{ $bParams['timezone'] ?? '-' }}</div><div class="adm-hint" style="margin-top: 0;">{{ __('Code Prefix') }} {{ json_encode($bParams['coding_prefixes'] ?? [], JSON_UNESCAPED_UNICODE) }} {{ __('· Attachments') }} {{ json_encode($bParams['attachment'] ?? [], JSON_UNESCAPED_UNICODE) }}</div></div>
                <div><div class="adm-muted">{{ __('Config Key') }}</div><div class="adm-code">{{ $bConfig !== [] ? implode(', ', array_map('strval', array_keys($bConfig))) : '-' }}</div></div>
            </div>

            @if ($bLlm !== [])
                <div class="adm-hint" style="margin-top: 10px;">
                    {{ __('Default LLM provider:') }}{{ $bLlm['default_provider'] ?? '-' }}
                    @foreach ($bProviders as $providerName => $provider)
                        @if (is_array($provider))
                            · {{ $providerName }}: {{ $provider['model'] ?? '-' }}{{ __('(secret') }} {{ ($provider['has_api_key'] ?? false) ? __('Configured ').($provider['api_key_masked'] ?? '****') : __('Not configured') }})
                        @endif
                    @endforeach
                </div>
            @endif

            @if ($bHealthErrors !== [])
                <div class="adm-flash-err" style="margin-top: 10px;">
                    @foreach ($bHealthErrors as $issue)
                        <div>{{ is_scalar($issue) ? $issue : json_encode($issue, JSON_UNESCAPED_UNICODE) }}</div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif
</div>
