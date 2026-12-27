<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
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
    return name === '' ? '我' : name.slice(0, 1).toUpperCase();
});
const expiresText = computed(() => (
    auth.state.expiresAt ? formatDateTime(auth.state.expiresAt, auth.timezone.value) : '当前浏览器会话内有效'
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
        toast.success(`${label}已复制`);
    } catch {
        toast.error('复制失败，请长按选择文本复制');
    }
}

async function startMfaSetup(): Promise<void> {
    if (mfaLoading.value) return;
    mfaLoading.value = true;
    try {
        const data = await api.post<MfaSetup>('/me/mfa/setup');
        if (!data || typeof data.secret !== 'string') throw new Error('双因子认证配置响应异常');
        mfaSetup.value = data;
        mfaMode.value = 'setup';
        mfaCode.value = '';
        toast.success('请用认证器录入密钥，或点击下方按钮打开认证器');
    } catch (err) {
        toast.error(errorMessage(err));
    } finally {
        mfaLoading.value = false;
    }
}

async function enableMfa(): Promise<void> {
    if (mfaLoading.value) return;
    if (mfaCode.value.trim() === '') {
        toast.error('请输入认证器中的 6 位动态码');
        return;
    }
    mfaLoading.value = true;
    try {
        await api.post('/me/mfa/enable', { code: mfaCode.value.trim() });
        mfaSetup.value = null;
        mfaCode.value = '';
        mfaMode.value = 'idle';
        await loadMfa();
        toast.success('双因子认证已开启');
    } catch (err) {
        toast.error(errorMessage(err));
    } finally {
        mfaLoading.value = false;
    }
}

async function disableMfa(): Promise<void> {
    if (mfaLoading.value) return;
    if (mfaPassword.value === '' || mfaCode.value.trim() === '') {
        toast.error('请输入密码与当前动态码或恢复码');
        return;
    }
    mfaLoading.value = true;
    try {
        await api.post('/me/mfa/disable', { password: mfaPassword.value, code: mfaCode.value.trim() });
        mfaPassword.value = '';
        mfaCode.value = '';
        mfaMode.value = 'idle';
        await loadMfa();
        toast.success('双因子认证已关闭');
    } catch (err) {
        toast.error(errorMessage(err));
    } finally {
        mfaLoading.value = false;
    }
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
        toast.success('账号信息已更新');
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
                    <h2 class="page-title" style="margin: 0">{{ auth.displayName.value || '未登录' }}</h2>
                    <span v-if="auth.isReadonly()" class="chip chip-warning">只读账号</span>
                    <span v-else-if="auth.mustChangePassword.value" class="chip chip-danger">需修改初始密码</span>
                </div>
                <p class="muted small" style="margin-top: 2px">@{{ user?.username ?? '—' }}</p>
            </div>
            <button type="button" class="btn btn-secondary btn-sm" :disabled="refreshing" @click="refresh">
                {{ refreshing ? '同步中…' : '同步' }}
            </button>
        </div>

        <div class="card">
            <dl class="kv-list">
                <dt>姓名</dt>
                <dd>{{ user?.name || '—' }}</dd>
                <dt>用户名</dt>
                <dd>{{ user?.username ?? '—' }}</dd>
                <dt>手机号</dt>
                <dd>{{ user?.mobile || '未填写' }}</dd>
                <dt>邮箱</dt>
                <dd>{{ user?.email || '未填写' }}</dd>
                <dt>所属租户</dt>
                <dd>
                    {{ user?.tenant_code || '—' }}
                    <span v-if="user?.tenant_id" class="muted small">（ID {{ user.tenant_id }}）</span>
                </dd>
                <dt>时区</dt>
                <dd>{{ user?.timezone || 'Asia/Shanghai' }}</dd>
                <dt>角色</dt>
                <dd>
                    <span v-if="roles.length === 0" class="muted">未分配角色</span>
                    <div v-else class="row row-wrap" style="gap: 6px">
                        <span v-for="role in roles" :key="role.role_code" class="chip" :class="role.is_readonly ? 'chip-warning' : 'chip-primary'">
                            {{ role.name || role.role_code }}
                            <template v-if="role.is_readonly"> · 只读</template>
                        </span>
                    </div>
                </dd>
                <dt>登录有效期</dt>
                <dd>{{ expiresText }}</dd>
                <dt>离线待提交</dt>
                <dd>
                    <RouterLink to="/scan" class="link-btn">{{ queue.total }} 项</RouterLink>
                    <span v-if="queue.total > 0" class="muted small">（{{ queue.pending }} 待提交 / {{ queue.failed }} 失败）</span>
                </dd>
                <dt>应用版本</dt>
                <dd>H5 v{{ runtime.version }}</dd>
            </dl>
        </div>

        <div class="card">
            <div class="row row-between">
                <h2 class="card-title" style="margin: 0">双因子认证（MFA）</h2>
                <span class="chip" :class="mfaError ? 'chip-warning' : mfa.enabled ? 'chip-success' : 'chip-warning'">{{ mfaError ? '加载失败' : mfa.enabled ? '已开启' : '未开启' }}</span>
            </div>
            <p class="muted small">使用 TOTP 认证器（Google Authenticator / 微软 Authenticator 等）保护账号登录；开启后登录需额外输入 6 位动态码或恢复码。</p>
            <div v-if="mfaError" class="banner banner-warning" role="alert" style="margin-top: 10px">
                <span>MFA 状态加载失败，无法确认当前状态。</span>
                <button type="button" class="link-btn" @click="loadMfa">重试</button>
            </div>
            <template v-if="!mfaError && !mfa.enabled && mfaSetup === null">
                <button type="button" class="btn btn-secondary btn-block" :disabled="mfaLoading" @click="startMfaSetup">
                    {{ mfaLoading ? '生成中…' : '开启双因子认证' }}
                </button>
            </template>

            <template v-if="!mfaError && mfaSetup !== null">
                <div class="kv-list" style="margin-top: 10px">
                    <div>
                        <span class="muted small">手动录入密钥</span>
                        <div class="row" style="align-items: flex-start; gap: 8px;">
                            <div class="mono" style="word-break: break-all; flex: 1">{{ mfaSetup.secret }}</div>
                            <button type="button" class="btn btn-secondary btn-sm" @click="copyText(mfaSetup.secret, '密钥')">复制</button>
                        </div>
                    </div>
                    <div>
                        <span class="muted small">恢复码（仅显示一次，请妥善保存）</span>
                        <div class="row" style="align-items: flex-start; gap: 8px;">
                            <div class="mono" style="word-break: break-all; flex: 1">{{ mfaSetup.recovery_codes.join('  ') }}</div>
                            <button type="button" class="btn btn-secondary btn-sm" @click="copyText(mfaSetup.recovery_codes.join('  '), '恢复码')">复制</button>
                        </div>
                    </div>
                </div>
                <a v-if="otpauthLink" class="btn btn-secondary btn-block" style="margin-top: 10px" :href="otpauthLink">在认证器 App 中打开</a>
                <div class="form-group" style="margin-top: 10px">
                    <label class="form-label" for="mfa-enable-code">认证器动态码</label>
                    <input id="mfa-enable-code" v-model="mfaCode" class="input" inputmode="numeric" autocomplete="one-time-code" placeholder="输入 6 位动态码" />
                </div>
                <div class="btn-row">
                    <button type="button" class="btn btn-primary" :disabled="mfaLoading" @click="enableMfa">{{ mfaLoading ? '验证中…' : '确认开启' }}</button>
                    <button type="button" class="btn btn-secondary" :disabled="mfaLoading" @click="mfaSetup = null; mfaMode = 'idle'">取消</button>
                </div>
            </template>

            <template v-if="!mfaError && mfa.enabled">
                <p class="muted small">剩余恢复码：{{ mfa.recovery_codes_remaining }} 个</p>
                <button v-if="mfaMode !== 'disable'" type="button" class="btn btn-danger-outline btn-block" @click="mfaMode = 'disable'; mfaCode = ''; mfaPassword = ''">关闭双因子认证</button>
                <template v-if="mfaMode === 'disable'">
                    <div class="form-group">
                        <label class="form-label" for="mfa-disable-password">当前登录密码</label>
                        <input id="mfa-disable-password" v-model="mfaPassword" class="input" type="password" autocomplete="current-password" placeholder="输入当前密码" />
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="mfa-disable-code">动态码或恢复码</label>
                        <input id="mfa-disable-code" v-model="mfaCode" class="input" inputmode="numeric" autocomplete="one-time-code" placeholder="6 位动态码或恢复码" />
                    </div>
                    <div class="btn-row">
                        <button type="button" class="btn btn-danger" :disabled="mfaLoading" @click="disableMfa">{{ mfaLoading ? '提交中…' : '确认关闭' }}</button>
                        <button type="button" class="btn btn-secondary" :disabled="mfaLoading" @click="mfaMode = 'idle'; mfaPassword = ''; mfaCode = ''">取消</button>
                    </div>
                </template>
            </template>
        </div>

        <div class="section-title"><span>账号与设置</span></div>
        <div class="menu-list">
            <RouterLink to="/me/notification-preferences" class="menu-item">
                <span>通知偏好</span>
                <span class="muted small">免打扰 / 渠道 ›</span>
            </RouterLink>
            <RouterLink to="/change-password" class="menu-item">
                <span>修改密码</span>
                <span class="muted small">›</span>
            </RouterLink>
            <RouterLink to="/notifications" class="menu-item">
                <span>消息中心</span>
                <span class="muted small">›</span>
            </RouterLink>
            <RouterLink to="/scan" class="menu-item">
                <span>扫码 / 补充材料</span>
                <span class="muted small">草稿与离线队列 ›</span>
            </RouterLink>
        </div>

        <div class="btn-row" style="margin-top: 16px">
            <button type="button" class="btn btn-secondary btn-block" @click="openLogout('logout')">退出登录</button>
            <button type="button" class="btn btn-danger-outline btn-block" @click="openLogout('logout-all')">退出所有设备</button>
        </div>
        <p class="muted small" style="margin: 10px 2px 0">
            退出登录会清除本机当前账号的草稿与离线队列；未提交的离线表单请先联网提交。
        </p>

        <div v-if="confirmAction !== null" class="sheet-backdrop" role="dialog" aria-modal="true" aria-labelledby="logout-sheet-title" @click.self="closeLogout">
            <div ref="logoutSheet" class="sheet" tabindex="-1" @keydown.esc="closeLogout">
                <h2 id="logout-sheet-title">{{ confirmAction === 'logout-all' ? '退出所有设备' : '退出登录' }}</h2>
                <p v-if="confirmAction === 'logout-all'" class="banner banner-warning">
                    将注销当前账号在所有设备上的登录会话，包括本机；本机当前账号的草稿与离线队列也会被清除。
                </p>
                <p v-else class="muted">
                    将退出当前登录并清除本机当前账号的草稿与离线队列，确定继续吗？
                </p>
                <div class="sheet-actions">
                    <button type="button" class="btn btn-secondary" :disabled="loggingOut" @click="closeLogout">取消</button>
                    <button type="button" class="btn btn-danger" :disabled="loggingOut" @click="confirmLogout">
                        {{ loggingOut ? '退出中…' : '确认退出' }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
