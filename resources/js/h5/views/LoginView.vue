<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { auth } from '../lib/auth';
import { ApiError } from '../lib/http';
import { errorMessage, safeInternalPath } from '../lib/util';
import { toast } from '../lib/toast';

const route = useRoute();
const router = useRouter();

const tenantCode = ref('');
const username = ref('');
const password = ref('');
const mfaCode = ref('');
const showPassword = ref(false);
const submitting = ref(false);
const formError = ref('');
const fieldErrors = reactive({ tenant_code: '', username: '', password: '', mfa_code: '' });

const infoMessage = computed(() => {
    if (route.query.expired) return '登录已过期，请重新登录';
    if (route.query.logged_out) return '已安全退出登录';
    if (route.query.password_changed) return '密码已更新，请使用新密码登录';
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
            formError.value = '用户名或密码错误，请重新输入';
            break;
        case 'ACCOUNT_LOCKED':
            formError.value = '账号已被锁定，请稍后重试或联系管理员';
            break;
        case 'MFA_REQUIRED':
            fieldErrors.mfa_code = '请输入双因子认证动态码';
            break;
        case 'MFA_INVALID_CODE':
            fieldErrors.mfa_code = '双因子认证动态码或恢复码不正确';
            break;
        case 'MFA_LOCKED':
            formError.value = '双因子认证尝试过于频繁，请稍后再试';
            break;
        case 'RATE_LIMITED':
            formError.value = '登录尝试过于频繁，请稍后再试';
            break;
        case 'TENANT_REQUIRED':
            fieldErrors.tenant_code = '请输入企业编码';
            break;
        case 'TENANT_NOT_FOUND':
            fieldErrors.tenant_code = '企业编码不存在，请核对后重试';
            break;
        case 'TENANT_TERMINATED':
        case 'TENANT_INACTIVE':
        case 'TENANT_FROZEN':
            fieldErrors.tenant_code = '该企业当前不可用，请联系管理员';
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
        fieldErrors.username = '请输入用户名';
        hasError = true;
    }
    if (password.value === '') {
        fieldErrors.password = '请输入密码';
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
            toast.success('登录成功');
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
            <div class="auth-logo" aria-hidden="true">智</div>
            <h1>行业智脑 · 移动工作台</h1>
            <p>现场扫码、动态表单、审批待办与消息通知</p>
        </div>

        <div class="auth-card">
            <p v-if="infoMessage" class="banner banner-info" role="status">{{ infoMessage }}</p>
            <p v-if="formError" class="banner banner-danger" role="alert">{{ formError }}</p>

            <form novalidate @submit.prevent="onSubmit">
                <div class="form-group">
                    <label class="form-label" for="login-tenant">企业编码（可选）</label>
                    <input
                        id="login-tenant"
                        v-model="tenantCode"
                        class="input"
                        :class="{ 'has-error': Boolean(fieldErrors.tenant_code) }"
                        type="text"
                        autocomplete="organization"
                        autocapitalize="off"
                        spellcheck="false"
                        placeholder="未配置默认企业时填写"
                        :aria-invalid="fieldErrors.tenant_code ? 'true' : undefined"
                        aria-describedby="login-tenant-error"
                        @input="fieldErrors.tenant_code = ''"
                    />
                    <p v-if="fieldErrors.tenant_code" id="login-tenant-error" class="field-error" role="alert">{{ fieldErrors.tenant_code }}</p>
                </div>

                <div class="form-group">
                    <label class="form-label" for="login-username">
                        用户名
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
                        placeholder="请输入用户名"
                        required
                        :aria-invalid="fieldErrors.username ? 'true' : undefined"
                        aria-describedby="login-username-error"
                        @input="fieldErrors.username = ''"
                    />
                    <p v-if="fieldErrors.username" id="login-username-error" class="field-error" role="alert">{{ fieldErrors.username }}</p>
                </div>

                <div class="form-group">
                    <label class="form-label" for="login-password">
                        密码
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
                            placeholder="请输入密码"
                            required
                            :aria-invalid="fieldErrors.password ? 'true' : undefined"
                            aria-describedby="login-password-error"
                            @input="fieldErrors.password = ''"
                        />
                        <button
                            type="button"
                            class="btn btn-secondary btn-sm"
                            :aria-label="showPassword ? '隐藏密码' : '显示密码'"
                            :aria-pressed="showPassword"
                            @click="showPassword = !showPassword"
                        >
                            {{ showPassword ? '隐藏' : '显示' }}
                        </button>
                    </div>
                    <p v-if="fieldErrors.password" id="login-password-error" class="field-error" role="alert">{{ fieldErrors.password }}</p>
                </div>

                <div class="form-group">
                    <label class="form-label" for="login-mfa-code">双因子认证验证码（已开启时填写）</label>
                    <input
                        id="login-mfa-code"
                        v-model="mfaCode"
                        class="input"
                        :class="{ 'has-error': Boolean(fieldErrors.mfa_code) }"
                        type="text"
                        inputmode="numeric"
                        autocomplete="one-time-code"
                        placeholder="6 位动态码或恢复码，未开启可留空"
                        :aria-invalid="fieldErrors.mfa_code ? 'true' : undefined"
                        aria-describedby="login-mfa-code-error"
                        @input="fieldErrors.mfa_code = ''"
                    />
                    <p v-if="fieldErrors.mfa_code" id="login-mfa-code-error" class="field-error" role="alert">{{ fieldErrors.mfa_code }}</p>
                </div>

                <button type="submit" class="btn btn-primary btn-block" :disabled="submitting" style="margin-top: 6px">
                    <span v-if="submitting" class="spinner spinner-sm" aria-hidden="true"></span>
                    {{ submitting ? '登录中…' : '登录' }}
                </button>
            </form>
        </div>

        <p class="auth-footer">
            登录即表示同意按企业安全策略使用本系统<br />
            连续多次失败将临时锁定账号 · 首次登录需修改初始密码
        </p>
    </div>
</template>
