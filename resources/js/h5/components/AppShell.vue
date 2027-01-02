<script setup lang="ts">
import { t } from '../lib/i18n';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { auth } from '../lib/auth';
import { fetchUnreadCount } from '../lib/business';
import { flushQueue, networkState } from '../lib/offline';
import { toast } from '../lib/toast';

const route = useRoute();
const router = useRouter();

const tabs = computed(() => [
    { key: 'todos' as const, to: '/todos', label: t('Todos') },
    { key: 'notifications' as const, to: '/notifications', label: t('Messages') },
    { key: 'scan' as const, to: '/scan', label: t('Scan') },
    { key: 'me' as const, to: '/me', label: t('My') },
]);

type TabKey = 'todos' | 'notifications' | 'scan' | 'me';

const unreadCount = ref(0);
const title = computed(() => (typeof route.meta.titleKey === 'string' ? t(route.meta.titleKey) : t('AI Industry')));
const activeTab = computed<TabKey | ''>(() => {
    const path = route.path;
    if (path.startsWith('/todos') || path.startsWith('/approvals') || path.startsWith('/forms')) return 'todos';
    if (path.startsWith('/notifications')) return 'notifications';
    if (path.startsWith('/scan')) return 'scan';
    if (path.startsWith('/me') || path.startsWith('/change-password')) return 'me';
    return '';
});
const showBack = computed(() => activeTab.value !== 'todos' || route.path.startsWith('/approvals') || route.path.startsWith('/forms') || route.name === 'not-found');
const badgeText = computed(() => (unreadCount.value > 99 ? '99+' : String(unreadCount.value)));

let unreadSeq = 0;
let unreadTimer: number | null = null;
let flushOnMount = true;

async function refreshUnread(): Promise<void> {
    if (!auth.isAuthenticated.value || !networkState.online) return;
    if (typeof document !== 'undefined' && document.visibilityState === 'hidden') return;
    const seq = ++unreadSeq;
    try {
        const count = await fetchUnreadCount();
        if (seq === unreadSeq) unreadCount.value = count;
    } catch {
        // Badge failures stay silent; page-level requests surface their own errors.
    }
}

async function autoFlush(): Promise<void> {
    if (!auth.isAuthenticated.value || !networkState.online) return;
    const result = await flushQueue(auth.scope.value);
    if (result.succeeded > 0) {
        toast.success(t('Auto-submitted {0} offline forms', [result.succeeded]));
        void refreshUnread();
    }
    if (result.failed > 0) {
        toast.error(t('{0} offline forms failed validation; check the Scan page', [result.failed]));
    }
}

function goBack(): void {
    if (typeof window !== 'undefined' && window.history.length > 1) {
        router.back();
    } else {
        void router.push('/todos');
    }
}

function onUnreadEvent(): void {
    void refreshUnread();
}

function onVisibility(): void {
    if (typeof document !== 'undefined' && document.visibilityState === 'visible') {
        void refreshUnread();
    }
}

watch(() => route.fullPath, () => {
    void refreshUnread();
    void autoFlush();
});

watch(() => networkState.online, (online) => {
    if (online) {
        void refreshUnread();
        void autoFlush();
    }
});

onMounted(() => {
    if (typeof window !== 'undefined') {
        window.addEventListener('h5:unread-changed', onUnreadEvent);
        unreadTimer = window.setInterval(() => void refreshUnread(), 60000);
        document.addEventListener('visibilitychange', onVisibility);
    }
    void refreshUnread();
    if (flushOnMount) {
        flushOnMount = false;
        void autoFlush();
    }
});

onBeforeUnmount(() => {
    if (typeof window !== 'undefined') {
        window.removeEventListener('h5:unread-changed', onUnreadEvent);
        if (unreadTimer !== null) window.clearInterval(unreadTimer);
        document.removeEventListener('visibilitychange', onVisibility);
    }
});
</script>

<template>
    <div class="h5-app">
        <header class="app-header" :class="{ 'with-back': showBack }">
            <button v-if="showBack" type="button" class="header-btn" :aria-label="t('Back')" @click="goBack">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <polyline points="15 18 9 12 15 6" />
                </svg>
            </button>
            <span v-else class="header-spacer"></span>
            <h1>{{ title }}</h1>
            <RouterLink to="/notifications" class="header-btn" :aria-label="t('Notifications')">
                <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9" />
                    <path d="M13.73 21a2 2 0 0 1-3.46 0" />
                </svg>
                <span v-if="unreadCount > 0" class="header-badge">{{ badgeText }}</span>
            </RouterLink>
        </header>

        <div v-if="!networkState.online" class="offline-banner" role="status">
            {{ t('Offline: you can keep filling forms; the offline queue submits automatically once online') }}
        </div>

        <main class="app-main">
            <slot />
        </main>

        <nav class="bottom-nav" :aria-label="t('Main navigation')">
            <RouterLink
                v-for="tab in tabs"
                :key="tab.key"
                :to="tab.to"
                :class="{ 'router-link-active': activeTab === tab.key }"
                :aria-current="activeTab === tab.key ? 'page' : undefined"
            >
                <span class="nav-icon" aria-hidden="true">
                    <svg v-if="tab.key === 'todos'" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="4" y="4" width="16" height="16" rx="3" />
                        <path d="M8 9h8M8 13h8M8 17h5" />
                    </svg>
                    <svg v-else-if="tab.key === 'notifications'" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9" />
                        <path d="M13.73 21a2 2 0 0 1-3.46 0" />
                    </svg>
                    <svg v-else-if="tab.key === 'scan'" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M4 8V5a1 1 0 0 1 1-1h3M16 4h3a1 1 0 0 1 1 1v3M20 16v3a1 1 0 0 1-1 1h-3M8 20H5a1 1 0 0 1-1-1v-3M4 12h16" />
                    </svg>
                    <svg v-else width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="8" r="4" />
                        <path d="M4 20c0-3.5 3.6-6 8-6s8 2.5 8 6" />
                    </svg>
                    <span v-if="tab.key === 'notifications' && unreadCount > 0" class="nav-badge">{{ badgeText }}</span>
                </span>
                <span>{{ tab.label }}</span>
            </RouterLink>
        </nav>
    </div>
</template>
