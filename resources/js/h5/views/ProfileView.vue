<script setup lang="ts">
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import { auth } from '../lib/auth';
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

const refreshing = ref(false);
const confirmAction = ref<'logout' | 'logout-all' | null>(null);
const loggingOut = ref(false);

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
            <button type="button" class="btn btn-secondary btn-block" @click="confirmAction = 'logout'">退出登录</button>
            <button type="button" class="btn btn-danger-outline btn-block" @click="confirmAction = 'logout-all'">退出所有设备</button>
        </div>
        <p class="muted small" style="margin: 10px 2px 0">
            退出登录会清除本机当前账号的草稿与离线队列；未提交的离线表单请先联网提交。
        </p>

        <div v-if="confirmAction !== null" class="sheet-backdrop" role="dialog" aria-modal="true" aria-labelledby="logout-sheet-title" @click.self="loggingOut || (confirmAction = null)">
            <div class="sheet">
                <h2 id="logout-sheet-title">{{ confirmAction === 'logout-all' ? '退出所有设备' : '退出登录' }}</h2>
                <p v-if="confirmAction === 'logout-all'" class="banner banner-warning">
                    将注销当前账号在所有设备上的登录会话，包括本机；本机当前账号的草稿与离线队列也会被清除。
                </p>
                <p v-else class="muted">
                    将退出当前登录并清除本机当前账号的草稿与离线队列，确定继续吗？
                </p>
                <div class="sheet-actions">
                    <button type="button" class="btn btn-secondary" :disabled="loggingOut" @click="confirmAction = null">取消</button>
                    <button type="button" class="btn btn-danger" :disabled="loggingOut" @click="confirmLogout">
                        {{ loggingOut ? '退出中…' : '确认退出' }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
