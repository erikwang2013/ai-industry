<script setup lang="ts">
import { locale, preloadLocale, setLocale, t } from '../lib/i18n';
import { computed, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { auth } from '../lib/auth';
import { ApiError } from '../lib/http';
import { errorMessage, safeInternalPath } from '../lib/util';
import { toast } from '../lib/toast';

const route = useRoute();
const router = useRouter();

async function toggleLocale(): Promise<void> {
    const next = locale.value === 'en' ? 'zh-CN' : 'en';
    await preloadLocale(next);
    setLocale(next);
}

const tenantCode = ref('');
const username = ref('');
const password = ref('');
const mfaCode = ref('');
const showPassword = ref(false);
const submitting = ref(false);
const formError = ref('');
const fieldErrors = reactive({ tenant_code: '', username: '', password: '', mfa_code: '' });

const infoMessage = computed(() => {
    if (route.query.expired) return t('Login expired; please sign in again');
    if (route.query.logged_out) return t('Signed out');
    if (route.query.password_changed) return t('Password updated; sign in with the new password');
    return '';
});

function clearErrors(): void {
    formError.value = '';
    fieldErrors.tenant_code = '';
    fieldErrors.username = '';
    fieldErrors.password = '';
    fieldErrors.mfa_code = '';
}

function applyLoginError(error: unknown): void {
    clearErrors();
    if (!(error instanceof ApiError)) {
        formError.value = errorMessage(error);
        return;
    }
    const errors = error.errors ?? {};
    if (Object.keys(errors).length > 0) {
        fieldErrors.tenant_code = errors.tenant_code?.[0] ?? '';
        fieldErrors.username = errors.username?.[0] ?? '';
        fieldErrors.password = errors.password?.[0] ?? '';
        fieldErrors.mfa_code = errors.mfa_code?.[0] ?? '';
        if (!fieldErrors.tenant_code && !fieldErrors.username && !fieldErrors.password && !fieldErrors.mfa_code) {
            formError.value = errorMessage(error);
        }
        return;
    }
    switch (error.code) {
        case 'INVALID_CREDENTIALS':
            formError.value = t('Incorrect username or password; please try again');
            break;
        case 'ACCOUNT_LOCKED':
            formError.value = t('Account is locked; try again later or contact your administrator');
            break;
        case 'MFA_REQUIRED':
            fieldErrors.mfa_code = t('Please enter the MFA code');
            break;
        case 'MFA_INVALID_CODE':
            fieldErrors.mfa_code = t('Invalid MFA code or recovery code');
            break;
        case 'MFA_LOCKED':
            formError.value = t('Too many MFA attempts; please try again later');
            break;
        case 'RATE_LIMITED':
            formError.value = t('Too many login attempts; please try again later');
            break;
        case 'TENANT_REQUIRED':
            fieldErrors.tenant_code = t('Please enter the tenant code');
            break;
        case 'TENANT_NOT_FOUND':
            fieldErrors.tenant_code = t('Tenant code not found; please check and try again');
            break;
        case 'TENANT_TERMINATED':
        case 'TENANT_INACTIVE':
        case 'TENANT_FROZEN':
            fieldErrors.tenant_code = t('This enterprise is currently unavailable; contact your administrator');
            break;
        default:
            formError.value = errorMessage(error);
    }
}

async function onSubmit(): Promise<void> {
    if (submitting.value) return;
    clearErrors();
    let hasError = false;
    if (username.value.trim() === '') {
        fieldErrors.username = t('Please enter your username');
        hasError = true;
    }
    if (password.value === '') {
        fieldErrors.password = t('Please enter your password');
        hasError = true;
    }
    if (hasError) return;
    submitting.value = true;
    try {
        const result = await auth.login({
            tenant_code: tenantCode.value,
            username: username.value,
            password: password.value,
            mfa_code: mfaCode.value,
        });
        const redirect = safeInternalPath(route.query.redirect) ?? '/todos';
        if (result.must_change_password) {
            await router.replace({ path: '/change-password', query: { redirect } });
        } else {
            toast.success(t('Signed in'));
            await router.replace(redirect === '/change-password' ? '/todos' : redirect);
        }
    } catch (error) {
        applyLoginError(error);
    } finally {
        submitting.value = false;
    }
}
</script>

<template>
    <div class="auth-wrap">
        <div class="auth-brand">
            <div class="auth-logo" aria-hidden="true">{{ t('AI') }}</div>
            <h1>{{ t('AI Industry · Mobile Workbench') }}</h1>
            <p>{{ t('On-site scanning, dynamic forms, approvals and notifications') }}</p>
        </div>

        <div class="auth-card">
            <p v-if="infoMessage" class="banner banner-info" role="status">{{ infoMessage }}</p>
            <p v-if="formError" class="banner banner-danger" role="alert">{{ formError }}</p>

            <form novalidate @submit.prevent="onSubmit">
                <div class="form-group">
                    <label class="form-label" for="login-tenant">{{ t('Tenant code (optional)') }}</label>
                    <input
                        id="login-tenant"
                        v-model="tenantCode"
                        class="input"
                        :class="{ 'has-error': Boolean(fieldErrors.tenant_code) }"
                        type="text"
                        autocomplete="organization"
                        autocapitalize="off"
                        spellcheck="false"
                        :placeholder="t('Fill in when no default tenant is configured')"
                        :aria-invalid="fieldErrors.tenant_code ? 'true' : undefined"
                        aria-describedby="login-tenant-error"
                        @input="fieldErrors.tenant_code = ''"
                    />
                    <p v-if="fieldErrors.tenant_code" id="login-tenant-error" class="field-error" role="alert">{{ fieldErrors.tenant_code }}</p>
                </div>

                <div class="form-group">
                    <label class="form-label" for="login-username">
                        {{ t('Username') }}
                        <span class="required" aria-hidden="true">*</span>
                    </label>
                    <input
                        id="login-username"
                        v-model="username"
                        class="input"
                        :class="{ 'has-error': Boolean(fieldErrors.username) }"
                        type="text"
                        autocomplete="username"
                        autocapitalize="off"
                        spellcheck="false"
                        :placeholder="t('Please enter your username')"
                        required
                        :aria-invalid="fieldErrors.username ? 'true' : undefined"
                        aria-describedby="login-username-error"
                        @input="fieldErrors.username = ''"
                    />
                    <p v-if="fieldErrors.username" id="login-username-error" class="field-error" role="alert">{{ fieldErrors.username }}</p>
                </div>

                <div class="form-group">
                    <label class="form-label" for="login-password">
                        {{ t('Password') }}
                        <span class="required" aria-hidden="true">*</span>
                    </label>
                    <div class="input-with-btn">
                        <input
                            id="login-password"
                            v-model="password"
                            class="input"
                            :class="{ 'has-error': Boolean(fieldErrors.password) }"
                            :type="showPassword ? 'text' : 'password'"
                            autocomplete="current-password"
                            :placeholder="t('Please enter your password')"
                            required
                            :aria-invalid="fieldErrors.password ? 'true' : undefined"
                            aria-describedby="login-password-error"
                            @input="fieldErrors.password = ''"
                        />
                        <button
                            type="button"
                            class="btn btn-secondary btn-sm"
                            :aria-label="showPassword ? t('Hide password') : t('Show password')"
                            :aria-pressed="showPassword"
                            @click="showPassword = !showPassword"
                        >
                            {{ showPassword ? t('Hide') : t('Show') }}
                        </button>
                    </div>
                    <p v-if="fieldErrors.password" id="login-password-error" class="field-error" role="alert">{{ fieldErrors.password }}</p>
                </div>

                <div class="form-group">
                    <label class="form-label" for="login-mfa-code">{{ t('MFA code (required when enabled)') }}</label>
                    <input
                        id="login-mfa-code"
                        v-model="mfaCode"
                        class="input"
                        :class="{ 'has-error': Boolean(fieldErrors.mfa_code) }"
                        type="text"
                        inputmode="numeric"
                        autocomplete="one-time-code"
                        :placeholder="t('6-digit code or recovery code; leave blank if MFA is not enabled')"
                        :aria-invalid="fieldErrors.mfa_code ? 'true' : undefined"
                        aria-describedby="login-mfa-code-error"
                        @input="fieldErrors.mfa_code = ''"
                    />
                    <p v-if="fieldErrors.mfa_code" id="login-mfa-code-error" class="field-error" role="alert">{{ fieldErrors.mfa_code }}</p>
                </div>

                <button type="submit" class="btn btn-primary btn-block" :disabled="submitting" style="margin-top: 6px">
                    <span v-if="submitting" class="spinner spinner-sm" aria-hidden="true"></span>
                    {{ submitting ? t('Signing in…') : t('Sign In') }}
                </button>
            </form>
        </div>

        <p class="auth-footer">
            {{ t('Signing in means you agree to use this system under enterprise security policy') }}<br />
            {{ t('Multiple consecutive failures temporarily lock the account · initial password must be changed on first sign-in') }}
        </p>
        <div class="row" style="justify-content: center; margin-top: 12px">
            <button type="button" class="link-btn" @click="toggleLocale">{{ locale === 'en' ? '\u4e2d\u6587' : 'English' }}</button>
        </div>
    </div>
</template>
