<script setup lang="ts">
import { t } from '../lib/i18n';
import { computed, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { auth } from '../lib/auth';
import { ApiError } from '../lib/http';
import { errorMessage, passwordPolicyError, safeInternalPath } from '../lib/util';
import { toast } from '../lib/toast';

const route = useRoute();
const router = useRouter();

const forced = computed(() => auth.mustChangePassword.value);
const oldPassword = ref('');
const newPassword = ref('');
const confirmPassword = ref('');
const showPasswords = ref(false);
const submitting = ref(false);
const generalError = ref('');
const fieldErrors = reactive({ old_password: '', new_password: '', confirm_password: '' });

function clearErrors(): void {
    generalError.value = '';
    fieldErrors.old_password = '';
    fieldErrors.new_password = '';
    fieldErrors.confirm_password = '';
}

function applyServerError(error: unknown): void {
    clearErrors();
    if (!(error instanceof ApiError)) {
        generalError.value = errorMessage(error);
        return;
    }
    const errors = error.errors ?? {};
    if (error.code === 'INVALID_OLD_PASSWORD' || errors.old_password) {
        fieldErrors.old_password = t('Current password is incorrect');
    }
    if (error.code === 'PASSWORD_POLICY_VIOLATION' || errors.new_password) {
        fieldErrors.new_password = passwordPolicyError(newPassword.value)
            ?? t('New password does not meet the security policy: at least 10 characters with at least 3 of uppercase, lowercase, digits and symbols');
    }
    if (error.code === 'PASSWORD_REUSED') {
        fieldErrors.new_password = t('New password cannot match the last 3 passwords');
    }
    if (!fieldErrors.old_password && !fieldErrors.new_password && !fieldErrors.confirm_password) {
        generalError.value = errorMessage(error);
    }
}

async function onSubmit(): Promise<void> {
    if (submitting.value) return;
    clearErrors();
    if (oldPassword.value === '') {
        fieldErrors.old_password = t('Please enter the current password');
        return;
    }
    if (newPassword.value === '') {
        fieldErrors.new_password = t('Please enter a new password');
        return;
    }
    const policy = passwordPolicyError(newPassword.value);
    if (policy) {
        fieldErrors.new_password = policy;
        return;
    }
    if (newPassword.value === oldPassword.value) {
        fieldErrors.new_password = t('New password cannot be the same as the current password');
        return;
    }
    if (confirmPassword.value !== newPassword.value) {
        fieldErrors.confirm_password = t('The two new passwords do not match');
        return;
    }

    submitting.value = true;
    try {
        await auth.changePassword(oldPassword.value, newPassword.value);
        toast.success(t('Password changed'));
        const redirect = safeInternalPath(route.query.redirect) ?? '/todos';
        await router.replace(redirect === '/change-password' ? '/todos' : redirect);
    } catch (error) {
        applyServerError(error);
    } finally {
        submitting.value = false;
    }
}

async function logout(): Promise<void> {
    await auth.logout();
    await router.replace({ path: '/login', query: { logged_out: '1' } });
}
</script>

<template>
    <div class="auth-wrap" style="justify-content: flex-start; padding-top: calc(18px + var(--h5-safe-top))">
        <div class="row-between" style="margin-bottom: 12px">
            <button v-if="!forced" type="button" class="btn btn-ghost btn-sm" @click="router.back()">{{ t('Back') }}</button>
            <span v-else></span>
            <h1 class="page-title" style="margin: 0">{{ t('Change Password') }}</h1>
            <span style="width: 44px"></span>
        </div>

        <p v-if="forced" class="banner banner-warning" role="status">
            {{ t('On first sign-in or after a password reset, change the initial password before continuing.') }}
        </p>
        <p v-if="generalError" class="banner banner-danger" role="alert">{{ generalError }}</p>

        <div class="auth-card">
            <form novalidate @submit.prevent="onSubmit">
                <div class="form-group">
                    <label class="form-label" for="cp-old">
                        {{ t('Current Password') }}
                        <span class="required" aria-hidden="true">*</span>
                    </label>
                    <input
                        id="cp-old"
                        v-model="oldPassword"
                        class="input"
                        :class="{ 'has-error': Boolean(fieldErrors.old_password) }"
                        :type="showPasswords ? 'text' : 'password'"
                        autocomplete="current-password"
                        :placeholder="t('Please enter the current password')"
                        :aria-invalid="fieldErrors.old_password ? 'true' : undefined"
                        aria-describedby="cp-old-error"
                        @input="fieldErrors.old_password = ''"
                    />
                    <p v-if="fieldErrors.old_password" id="cp-old-error" class="field-error" role="alert">{{ fieldErrors.old_password }}</p>
                </div>

                <div class="form-group">
                    <label class="form-label" for="cp-new">
                        {{ t('New Password') }}
                        <span class="required" aria-hidden="true">*</span>
                    </label>
                    <input
                        id="cp-new"
                        v-model="newPassword"
                        class="input"
                        :class="{ 'has-error': Boolean(fieldErrors.new_password) }"
                        :type="showPasswords ? 'text' : 'password'"
                        autocomplete="new-password"
                        :placeholder="t('At least 10 characters with 3 character types')"
                        :aria-invalid="fieldErrors.new_password ? 'true' : undefined"
                        aria-describedby="cp-new-help cp-new-error"
                        @input="fieldErrors.new_password = ''"
                    />
                    <p id="cp-new-help" class="field-help">
                        {{ t('At least 10 characters with at least 3 of uppercase, lowercase, digits and symbols; cannot match the last 3 passwords.') }}
                    </p>
                    <p v-if="fieldErrors.new_password" id="cp-new-error" class="field-error" role="alert">{{ fieldErrors.new_password }}</p>
                </div>

                <div class="form-group">
                    <label class="form-label" for="cp-confirm">
                        {{ t('Confirm New Password') }}
                        <span class="required" aria-hidden="true">*</span>
                    </label>
                    <input
                        id="cp-confirm"
                        v-model="confirmPassword"
                        class="input"
                        :class="{ 'has-error': Boolean(fieldErrors.confirm_password) }"
                        :type="showPasswords ? 'text' : 'password'"
                        autocomplete="new-password"
                        :placeholder="t('Re-enter the new password')"
                        :aria-invalid="fieldErrors.confirm_password ? 'true' : undefined"
                        aria-describedby="cp-confirm-error"
                        @input="fieldErrors.confirm_password = ''"
                    />
                    <p v-if="fieldErrors.confirm_password" id="cp-confirm-error" class="field-error" role="alert">{{ fieldErrors.confirm_password }}</p>
                </div>

                <label class="switch" style="margin-bottom: 8px">
                    <input v-model="showPasswords" type="checkbox" />
                    <span class="switch-track" aria-hidden="true"></span>
                    <span>{{ t('Show password') }}</span>
                </label>

                <button type="submit" class="btn btn-primary btn-block" :disabled="submitting">
                    <span v-if="submitting" class="spinner spinner-sm" aria-hidden="true"></span>
                    {{ submitting ? t('Submitting…') : t('Confirm Change') }}
                </button>
            </form>
        </div>

        <div v-if="forced" style="text-align: center; margin-top: 16px">
            <button type="button" class="link-btn" @click="logout">{{ t('Sign out and use another account') }}</button>
        </div>
    </div>
</template>
