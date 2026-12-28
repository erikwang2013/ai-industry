<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import StateBlock from '../components/StateBlock.vue';
import { auth } from '../lib/auth';
import {
    listNotifications,
    markAllNotificationsRead,
    markNotificationRead,
    type NotificationItem,
} from '../lib/business';
import { networkState } from '../lib/offline';
import { toast } from '../lib/toast';
import {
    errorMessage,
    formatDateTime,
    internalPathFromUrl,
    safeExternalUrl,
    safeInternalPath,
} from '../lib/util';

type NotificationTarget =
    | { type: 'internal'; path: string }
    | { type: 'external'; url: string }
    | { type: 'invalid' }
    | null;

const router = useRouter();
const timezone = auth.timezone;

const items = ref<NotificationItem[]>([]);
const page = ref(1);
const lastPage = ref(1);
const total = ref(0);
const hasMore = ref(false);
const unreadOnly = ref(false);
const loading = ref(true);
const loadingMore = ref(false);
const error = ref('');
const loadMoreError = ref('');
const markingIds = ref<number[]>([]);
const markingAll = ref(false);
let reqSeq = 0;

const unreadInView = ref(0);

function emitUnreadChanged(): void {
    if (typeof window !== 'undefined') window.dispatchEvent(new CustomEvent('h5:unread-changed'));
}

function syncUnreadCount(): void {
    unreadInView.value = items.value.filter((item) => item.isUnread).length;
}

async function load(reset = false): Promise<void> {
    if (!reset && (loadingMore.value || !hasMore.value || loading.value)) return;
    const nextPage = reset ? 1 : page.value + 1;
    const requestId = ++reqSeq;
    if (reset) {
        loading.value = true;
        error.value = '';
        loadMoreError.value = '';
    } else {
        loadingMore.value = true;
        loadMoreError.value = '';
    }
    try {
        const res = await listNotifications({ page: nextPage, perPage: 20, unread: unreadOnly.value });
        if (requestId !== reqSeq) return;
        if (reset) {
            items.value = res.items;
        } else {
            const seen = new Set(items.value.map((item) => item.id));
            items.value = [...items.value, ...res.items.filter((item) => !seen.has(item.id))];
        }
        page.value = res.page;
        lastPage.value = res.lastPage;
        total.value = res.total;
        hasMore.value = res.hasMore;
        syncUnreadCount();
        emitUnreadChanged();
    } catch (err) {
        if (requestId !== reqSeq) return;
        const message = !networkState.online ? '当前处于离线状态，消息中心需要联网获取，请联网后重试' : errorMessage(err);
        if (reset) {
            error.value = message;
        } else {
            loadMoreError.value = message;
        }
    } finally {
        if (requestId === reqSeq) {
            loading.value = false;
            loadingMore.value = false;
        }
    }
}

function switchFilter(unread: boolean): void {
    if (unreadOnly.value === unread) return;
    unreadOnly.value = unread;
    void load(true);
}

function refresh(): void {
    void load(true);
}

function targetFor(item: NotificationItem): NotificationTarget {
    const rawUrl = item.url.trim();
    if (rawUrl !== '') {
        const internal = safeInternalPath(rawUrl) ?? internalPathFromUrl(rawUrl);
        if (internal) return { type: 'internal', path: internal };
        const external = safeExternalUrl(rawUrl);
        if (external) return { type: 'external', url: external };
        if (rawUrl.startsWith('/') || rawUrl.startsWith('//') || /^[a-z][a-z0-9+.-]*:/i.test(rawUrl) || rawUrl.includes('\\')) {
            return { type: 'invalid' };
        }
        // Plain text URL field without scheme is not trusted as a navigation target.
        if (/^https?:/i.test(rawUrl)) return { type: 'invalid' };
    }
    if (item.objectType !== '' && item.objectId !== null && item.objectId > 0) {
        return { type: 'internal', path: `/approvals/${encodeURIComponent(item.objectType)}/${item.objectId}` };
    }
    const match = /^([A-Za-z0-9_.-]+):(\d+)$/.exec(item.objectRef.trim());
    if (match) {
        return { type: 'internal', path: `/approvals/${encodeURIComponent(match[1])}/${match[2]}` };
    }
    return null;
}

async function markOne(item: NotificationItem): Promise<void> {
    if (!item.isUnread || markingIds.value.includes(item.id)) return;
    markingIds.value = [...markingIds.value, item.id];
    try {
        const res = await markNotificationRead(item.id);
        item.readAt = res.readAt;
        item.isUnread = false;
        total.value = Math.max(0, total.value - 1);
        syncUnreadCount();
        emitUnreadChanged();
    } catch (err) {
        toast.error(errorMessage(err));
    } finally {
        markingIds.value = markingIds.value.filter((id) => id !== item.id);
    }
}

async function markAll(): Promise<void> {
    if (markingAll.value) return;
    markingAll.value = true;
    try {
        const res = await markAllNotificationsRead();
        const now = new Date().toISOString();
        for (const item of items.value) {
            if (item.isUnread) {
                item.isUnread = false;
                item.readAt = now;
            }
        }
        syncUnreadCount();
        emitUnreadChanged();
        toast.success(res.updated > 0 ? `已将 ${res.updated} 条消息标为已读` : '没有未读消息');
        if (unreadOnly.value) await load(true);
    } catch (err) {
        toast.error(errorMessage(err));
    } finally {
        markingAll.value = false;
    }
}

async function openNotification(item: NotificationItem): Promise<void> {
    const target = targetFor(item);
    if (target && target.type === 'invalid') {
        toast.error('消息链接不受信任，已阻止跳转');
        return;
    }
    if (target?.type === 'external') {
        // Open before any await so the browser keeps the click's user activation.
        const win = window.open(target.url, '_blank', 'noopener,noreferrer');
        if (win) win.opener = null;
        if (item.isUnread) void markOne(item);
        return;
    }
    if (item.isUnread) await markOne(item);
    if (!target) {
        toast.info('该消息暂无关联业务');
        return;
    }
    if (target.type === 'internal') {
        await router.push(target.path);
    }
}

onMounted(() => {
    void load(true);
});
</script>

<template>
    <div>
        <div class="row-between" style="margin: 2px 2px 10px">
            <div>
                <h2 class="page-title" style="margin: 0">消息中心</h2>
                <p class="muted small">未读消息会同步到导航角标</p>
            </div>
            <button type="button" class="btn btn-secondary btn-sm" :disabled="loading" @click="refresh">
                {{ loading ? '刷新中…' : '刷新' }}
            </button>
        </div>

        <div class="filter-chips" role="group" aria-label="未读筛选">
            <button type="button" class="filter-chip" :class="{ active: !unreadOnly }" :aria-pressed="!unreadOnly" @click="switchFilter(false)">
                全部消息
            </button>
            <button type="button" class="filter-chip" :class="{ active: unreadOnly }" :aria-pressed="unreadOnly" @click="switchFilter(true)">
                仅看未读
            </button>
            <button
                type="button"
                class="btn btn-secondary btn-sm"
                style="margin-left: auto"
                :disabled="markingAll || (!unreadOnly && unreadInView === 0 && total === 0)"
                @click="markAll"
            >
                {{ markingAll ? '处理中…' : '全部标为已读' }}
            </button>
        </div>

        <StateBlock
            :loading="loading"
            :error="error"
            :empty="!loading && !error && items.length === 0"
            :empty-text="unreadOnly ? '暂无未读消息' : '暂无消息通知'"
            loading-text="正在加载消息…"
            @retry="load(true)"
        >
            <article v-for="item in items" :key="item.id" class="notification-item" :class="{ unread: item.isUnread }">
                <span v-if="item.isUnread" class="unread-dot" aria-label="未读"></span>
                <div class="grow">
                    <h3>
                        <button type="button" class="notif-title-btn" @click="openNotification(item)">{{ item.title }}</button>
                        <span v-if="item.isUnread" class="chip chip-danger">未读</span>
                    </h3>
                    <p v-if="item.body" class="notification-body">{{ item.body }}</p>
                    <div class="meta-row" style="margin-top: 6px">
                        <span>{{ formatDateTime(item.createdAt, timezone) }}</span>
                        <span v-if="item.objectRef" class="chip">{{ item.objectRef }}</span>
                        <span v-if="targetFor(item)?.type === 'invalid'" class="chip chip-warning">链接已拦截</span>
                    </div>
                    <div class="row row-wrap" style="margin-top: 8px">
                        <button
                            v-if="targetFor(item) && targetFor(item)?.type !== 'invalid'"
                            type="button"
                            class="btn btn-secondary btn-sm"
                            @click="openNotification(item)"
                        >
                            {{ targetFor(item)?.type === 'external' ? '查看详情（外部链接）' : '查看详情' }}
                        </button>
                        <button
                            v-if="item.isUnread"
                            type="button"
                            class="btn btn-secondary btn-sm"
                            :disabled="markingIds.includes(item.id)"
                            @click="markOne(item)"
                        >
                            {{ markingIds.includes(item.id) ? '处理中…' : '标为已读' }}
                        </button>
                    </div>
                </div>
            </article>

            <p v-if="loadMoreError" class="banner banner-danger" role="alert" style="margin: 10px 0 0">
                {{ loadMoreError }}
                <button type="button" class="link-btn" @click="load(false)">重试</button>
            </p>
            <div v-if="hasMore" style="text-align: center; margin: 12px 0">
                <button type="button" class="btn btn-secondary" :disabled="loadingMore" @click="load(false)">
                    {{ loadingMore ? '加载中…' : '加载更多' }}
                </button>
            </div>
            <p class="muted small" style="text-align: center; margin: 8px 0 4px">
                共 {{ total }} 条 · 第 {{ page }} / {{ lastPage }} 页
            </p>
        </StateBlock>
    </div>
</template>
