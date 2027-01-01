<script setup lang="ts">
import { SUPPORTED_LOCALES, locale, setLocale, t } from '../lib/i18n';
import { computed, nextTick, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { trapTabKey } from '../lib/a11y';
import { auth } from '../lib/auth';
import { api } from '../lib/client';
import { queueCounts, queueRevision } from '../lib/offline';
import { getRuntimeConfig } from '../lib/runtime';
import { toast } from '../lib/toast';
import { errorMessage, formatDateTime } from '../lib/util';

const router = useRouter();
const runtime = getRuntimeConfig();

const user = computed(() => auth.state.user);
const roles = computed(() => user.value?.roles ?? []);
const initials = computed(() => {
    const name = auth.displayName.value.trim();
    return name === '' ? t('Me') : name.slice(0, 1).toUpperCase();
});
const expiresText = computed(() => (
    auth.state.expiresAt ? formatDateTime(auth.state.expiresAt, auth.timezone.value) : t('Valid for the current browser session')
));
const queue = computed(() => {
    void queueRevision.value;
    return queueCounts(auth.scope.value);
});

interface MfaStatus {
    enabled: boolean;
    confirmed_at?: string | null;
    recovery_codes_remaining: number;
}

interface MfaSetup {
    secret: string;
    otpauth_uri: string;
    recovery_codes: string[];
}

const mfa = reactive<MfaStatus>({ enabled: false, confirmed_at: null, recovery_codes_remaining: 0 });
const mfaError = ref(false);
const mfaLoading = ref(false);
const mfaSetup = ref<MfaSetup | null>(null);
const mfaCode = ref('');
const mfaPassword = ref('');
const mfaMode = ref<'idle' | 'setup' | 'disable'>('idle');

async function loadMfa(): Promise<void> {
    mfaError.value = false;
    try {
        const data = await api.get<MfaStatus>('/me/mfa');
        if (data && typeof data === 'object') {
            Object.assign(mfa, data);
        }
    } catch {
        mfaError.value = true;
    }
}

const otpauthLink = computed(() => {
    const uri = mfaSetup.value?.otpauth_uri ?? '';
    return uri.startsWith('otpauth://') ? uri : '';
});

async function copyText(text: string, label: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
        toast.success(t('{0} copied', [label]));
    } catch {
        toast.error(t('Copy failed; long-press to select and copy the text'));
    }
}

async function startMfaSetup(): Promise<void> {
    if (mfaLoading.value) return;
    mfaLoading.value = true;
    try {
        const data = await api.post<MfaSetup>('/me/mfa/setup');
        if (!data || typeof data.secret !== 'string') throw new Error(t('Unexpected MFA configuration response'));
        mfaSetup.value = data;
        mfaMode.value = 'setup';
        mfaCode.value = '';
        toast.success(t('Add the secret to your authenticator, or tap the button below to open the authenticator'));
    } catch (err) {
        toast.error(errorMessage(err));
    } finally {
        mfaLoading.value = false;
    }
}

async function enableMfa(): Promise<void> {
    if (mfaLoading.value) return;
    if (mfaCode.value.trim() === '') {
        toast.error(t('Please enter the 6-digit code from your authenticator'));
        return;
    }
    mfaLoading.value = true;
    try {
        await api.post('/me/mfa/enable', { code: mfaCode.value.trim() });
        mfaSetup.value = null;
        mfaCode.value = '';
        mfaMode.value = 'idle';
        await loadMfa();
        toast.success(t('MFA enabled'));
    } catch (err) {
        toast.error(errorMessage(err));
    } finally {
        mfaLoading.value = false;
    }
}

async function disableMfa(): Promise<void> {
    if (mfaLoading.value) return;
    if (mfaPassword.value === '' || mfaCode.value.trim() === '') {
        toast.error(t('Please enter your password and current code or recovery code'));
        return;
    }
    mfaLoading.value = true;
    try {
        await api.post('/me/mfa/disable', { password: mfaPassword.value, code: mfaCode.value.trim() });
        mfaPassword.value = '';
        mfaCode.value = '';
        mfaMode.value = 'idle';
        await loadMfa();
        toast.success(t('MFA disabled'));
    } catch (err) {
        toast.error(errorMessage(err));
    } finally {
        mfaLoading.value = false;
    }
}

async function switchLocale(code: string): Promise<void> {
    const next = setLocale(code);
    try {
        if (auth.isAuthenticated.value) {
            await api.patch('/me/locale', { locale: next === 'zh-CN' ? 'zh_CN' : 'en' });
        }
    } catch {
        // Keep the local choice even if the preference API call fails.
    }
    if (typeof window !== 'undefined') window.location.reload();
}

onMounted(() => {
    void loadMfa();
});

const refreshing = ref(false);
const confirmAction = ref<'logout' | 'logout-all' | null>(null);
const loggingOut = ref(false);
const logoutSheet = ref<HTMLElement | null>(null);
let lastFocused: HTMLElement | null = null;

function openLogout(mode: 'logout' | 'logout-all'): void {
    lastFocused = typeof document !== 'undefined' ? (document.activeElement as HTMLElement | null) : null;
    confirmAction.value = mode;
    void nextTick(() => logoutSheet.value?.focus());
}

function closeLogout(): void {
    if (loggingOut.value) return;
    confirmAction.value = null;
    void nextTick(() => lastFocused?.focus());
}

async function refresh(): Promise<void> {
    if (refreshing.value) return;
    refreshing.value = true;
    try {
        await auth.refreshMe();
        toast.success(t('Account information updated'));
    } catch (err) {
        toast.error(errorMessage(err));
    } finally {
        refreshing.value = false;
    }
}

async function confirmLogout(): Promise<void> {
    if (loggingOut.value || confirmAction.value === null) return;
    loggingOut.value = true;
    const action = confirmAction.value;
    try {
        if (action === 'logout-all') {
            await auth.logoutAll();
            await router.replace({ path: '/login', query: { logged_out: 'all' } });
        } else {
            await auth.logout();
            await router.replace({ path: '/login', query: { logged_out: '1' } });
        }
    } catch (err) {
        toast.error(errorMessage(err));
    } finally {
        loggingOut.value = false;
        confirmAction.value = null;
    }
}
</script>

<template>
    <div>
        <div class="profile-card">
            <div class="profile-avatar" aria-hidden="true">{{ initials }}</div>
            <div class="grow">
                <div class="row row-wrap">
                    <h2 class="page-title" style="margin: 0">{{ auth.displayName.value || t('Not signed in') }}</h2>
                    <span v-if="auth.isReadonly()" class="chip chip-warning">{{ t('Read-only account') }}</span>
                    <span v-else-if="auth.mustChangePassword.value" class="chip chip-danger">{{ t('Password change required') }}</span>
                </div>
                <p class="muted small" style="margin-top: 2px">@{{ user?.username ?? '—' }}</p>
            </div>
            <button type="button" class="btn btn-secondary btn-sm" :disabled="refreshing" @click="refresh">
                {{ refreshing ? t('Syncing…') : t('Sync') }}
            </button>
        </div>

        <div class="card">
            <h2 class="card-title">{{ t('Language') }}</h2>
            <div class="row row-wrap" style="gap: 8px">
                <button
                    v-for="item in SUPPORTED_LOCALES"
                    :key="item.code"
                    type="button"
                    class="btn btn-sm"
                    :class="locale === item.code ? 'btn-primary' : 'btn-secondary'"
                    @click="switchLocale(item.code)"
                >
                    {{ item.label }}
                </button>
            </div>
        </div>

        <div class="card">
            <dl class="kv-list">
                <dt>{{ t('Name') }}</dt>
                <dd>{{ user?.name || '—' }}</dd>
                <dt>{{ t('Username') }}</dt>
                <dd>{{ user?.username ?? '—' }}</dd>
                <dt>{{ t('Mobile') }}</dt>
                <dd>{{ user?.mobile || t('Not provided') }}</dd>
                <dt>{{ t('Email') }}</dt>
                <dd>{{ user?.email || t('Not provided') }}</dd>
                <dt>{{ t('Tenant') }}</dt>
                <dd>
                    {{ user?.tenant_code || '—' }}
                    <span v-if="user?.tenant_id" class="muted small">(ID {{ user.tenant_id }})</span>
                </dd>
                <dt>{{ t('Timezone') }}</dt>
                <dd>{{ user?.timezone || 'Asia/Shanghai' }}</dd>
                <dt>{{ t('Role') }}</dt>
                <dd>
                    <span v-if="roles.length === 0" class="muted">{{ t('No roles assigned') }}</span>
                    <div v-else class="row row-wrap" style="gap: 6px">
                        <span v-for="role in roles" :key="role.role_code" class="chip" :class="role.is_readonly ? 'chip-warning' : 'chip-primary'">
                            {{ role.name || role.role_code }}
                            <template v-if="role.is_readonly"> {{ t('· Read-only') }}</template>
                        </span>
                    </div>
                </dd>
                <dt>{{ t('Session validity') }}</dt>
                <dd>{{ expiresText }}</dd>
                <dt>{{ t('Offline Pending') }}</dt>
                <dd>
                    <RouterLink to="/scan" class="link-btn">{{ queue.total }} {{ t('entries') }}</RouterLink>
                    <span v-if="queue.total > 0" class="muted small">({{ queue.pending }} {{ t('Pending /') }} {{ queue.failed }} {{ t('failed)') }}</span>
                </dd>
                <dt>{{ t('App Version') }}</dt>
                <dd>H5 v{{ runtime.version }}</dd>
            </dl>
        </div>

        <div class="card">
            <div class="row row-between">
                <h2 class="card-title" style="margin: 0">{{ t('Multi-Factor Authentication (MFA)') }}</h2>
                <span class="chip" :class="mfaError ? 'chip-warning' : mfa.enabled ? 'chip-success' : 'chip-warning'">{{ mfaError ? t('Failed to load') : mfa.enabled ? t('Enabled') : t('Not enabled') }}</span>
            </div>
            <p class="muted small">{{ t('Protect sign-in with a TOTP authenticator (Google Authenticator, Microsoft Authenticator, etc.); once enabled, sign-in requires an additional 6-digit code or recovery code.') }}</p>
            <div v-if="mfaError" class="banner banner-warning" role="alert" style="margin-top: 10px">
                <span>{{ t('Failed to load MFA status; cannot confirm the current state.') }}</span>
                <button type="button" class="link-btn" @click="loadMfa">{{ t('Retry') }}</button>
            </div>
            <template v-if="!mfaError && !mfa.enabled && mfaSetup === null">
                <button type="button" class="btn btn-secondary btn-block" :disabled="mfaLoading" @click="startMfaSetup">
                    {{ mfaLoading ? t('Generating…') : t('Enable MFA') }}
                </button>
            </template>

            <template v-if="!mfaError && mfaSetup !== null">
                <div class="kv-list" style="margin-top: 10px">
                    <div>
                        <span class="muted small">{{ t('Enter Secret Manually') }}</span>
                        <div class="row" style="align-items: flex-start; gap: 8px;">
                            <div class="mono" style="word-break: break-all; flex: 1">{{ mfaSetup.secret }}</div>
                            <button type="button" class="btn btn-secondary btn-sm" @click="copyText(mfaSetup.secret, t('Secret'))">{{ t('Copy') }}</button>
                        </div>
                    </div>
                    <div>
                        <span class="muted small">{{ t('Recovery Codes (shown once; keep them safe)') }}</span>
                        <div class="row" style="align-items: flex-start; gap: 8px;">
                            <div class="mono" style="word-break: break-all; flex: 1">{{ mfaSetup.recovery_codes.join('  ') }}</div>
                            <button type="button" class="btn btn-secondary btn-sm" @click="copyText(mfaSetup.recovery_codes.join('  '), t('Recovery Code'))">{{ t('Copy') }}</button>
                        </div>
                    </div>
                </div>
                <a v-if="otpauthLink" class="btn btn-secondary btn-block" style="margin-top: 10px" :href="otpauthLink">{{ t('Open in Authenticator App') }}</a>
                <div class="form-group" style="margin-top: 10px">
                    <label class="form-label" for="mfa-enable-code">{{ t('Authenticator Code') }}</label>
                    <input id="mfa-enable-code" v-model="mfaCode" class="input" inputmode="numeric" autocomplete="one-time-code" :placeholder="t('Enter 6-digit code')" />
                </div>
                <div class="btn-row">
                    <button type="button" class="btn btn-primary" :disabled="mfaLoading" @click="enableMfa">{{ mfaLoading ? t('Verifying…') : t('Confirm Enable') }}</button>
                    <button type="button" class="btn btn-secondary" :disabled="mfaLoading" @click="mfaSetup = null; mfaMode = 'idle'">{{ t('Cancel') }}</button>
                </div>
            </template>

            <template v-if="!mfaError && mfa.enabled">
                <p class="muted small">{{ t('Remaining recovery codes:') }}{{ mfa.recovery_codes_remaining }} {{ t('items') }}</p>
                <button v-if="mfaMode !== 'disable'" type="button" class="btn btn-danger-outline btn-block" @click="mfaMode = 'disable'; mfaCode = ''; mfaPassword = ''">{{ t('Disable MFA') }}</button>
                <template v-if="mfaMode === 'disable'">
                    <div class="form-group">
                        <label class="form-label" for="mfa-disable-password">{{ t('Current Login Password') }}</label>
                        <input id="mfa-disable-password" v-model="mfaPassword" class="input" type="password" autocomplete="current-password" :placeholder="t('Enter current password')" />
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="mfa-disable-code">{{ t('Code or Recovery Code') }}</label>
                        <input id="mfa-disable-code" v-model="mfaCode" class="input" inputmode="numeric" autocomplete="one-time-code" :placeholder="t('6-digit code or recovery code')" />
                    </div>
                    <div class="btn-row">
                        <button type="button" class="btn btn-danger" :disabled="mfaLoading" @click="disableMfa">{{ mfaLoading ? t('Submitting…') : t('Confirm Disable') }}</button>
                        <button type="button" class="btn btn-secondary" :disabled="mfaLoading" @click="mfaMode = 'idle'; mfaPassword = ''; mfaCode = ''">{{ t('Cancel') }}</button>
                    </div>
                </template>
            </template>
        </div>

        <div class="section-title"><span>{{ t('Account & Settings') }}</span></div>
        <div class="menu-list">
            <RouterLink to="/me/notification-preferences" class="menu-item">
                <span>{{ t('Notification Preferences') }}</span>
                <span class="muted small">{{ t('Do Not Disturb / Channels ›') }}</span>
            </RouterLink>
            <RouterLink to="/change-password" class="menu-item">
                <span>{{ t('Change Password') }}</span>
                <span class="muted small">›</span>
            </RouterLink>
            <RouterLink to="/notifications" class="menu-item">
                <span>{{ t('Notifications') }}</span>
                <span class="muted small">›</span>
            </RouterLink>
            <RouterLink to="/scan" class="menu-item">
                <span>{{ t('Scan / Supplemental Files') }}</span>
                <span class="muted small">{{ t('Drafts & Offline Queue ›') }}</span>
            </RouterLink>
        </div>

        <div class="btn-row" style="margin-top: 16px">
            <button type="button" class="btn btn-secondary btn-block" @click="openLogout('logout')">{{ t('Sign Out') }}</button>
            <button type="button" class="btn btn-danger-outline btn-block" @click="openLogout('logout-all')">{{ t('Sign Out Everywhere') }}</button>
        </div>
        <p class="muted small" style="margin: 10px 2px 0">
            {{ t('Signing out clears this device\'s drafts and offline queue for the current account; submit pending offline forms online first.') }}
        </p>

        <div v-if="confirmAction !== null" class="sheet-backdrop" role="dialog" aria-modal="true" aria-labelledby="logout-sheet-title" @click.self="closeLogout">
            <div ref="logoutSheet" class="sheet" tabindex="-1" @keydown.esc="closeLogout" @keydown.tab="trapTabKey($event, logoutSheet)">
                <h2 id="logout-sheet-title">{{ confirmAction === 'logout-all' ? t('Sign Out Everywhere') : t('Sign Out') }}</h2>
                <p v-if="confirmAction === 'logout-all'" class="banner banner-warning">
                    {{ t('This will sign out the current account on all devices, including this one; local drafts and the offline queue for this account will also be cleared.') }}
                </p>
                <p v-else class="muted">
                    {{ t('Sign out and clear this device\'s drafts and offline queue for the current account. Continue?') }}
                </p>
                <div class="sheet-actions">
                    <button type="button" class="btn btn-secondary" :disabled="loggingOut" @click="closeLogout">{{ t('Cancel') }}</button>
                    <button type="button" class="btn btn-danger" :disabled="loggingOut" @click="confirmLogout">
                        {{ loggingOut ? t('Signing out…') : t('Confirm Sign Out') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
