<script setup lang="ts">
import { t } from '../lib/i18n';
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import ApprovalCard from '../components/ApprovalCard.vue';
import StateBlock from '../components/StateBlock.vue';
import { auth } from '../lib/auth';
import {
    filterInboxItems,
    getManifest,
    listInbox,
    listOutbox,
    type ApprovalCardItem,
    type CardType,
    type Manifest,
    type OutboxResult,
    type PageResult,
} from '../lib/business';
import { networkState } from '../lib/offline';
import { errorMessage } from '../lib/util';

type TabKey = 'inbox' | 'submitted' | 'processed';

const router = useRouter();
const displayName = auth.displayName;
const timezone = auth.timezone;

const tab = ref<TabKey>('inbox');
const cardType = ref<CardType | 'all'>('all');
const result = ref<PageResult<ApprovalCardItem> | null>(null);
const outbox = ref<OutboxResult | null>(null);
const loading = ref(true);
const loadingMore = ref(false);
const error = ref('');
const loadMoreError = ref('');
const page = ref(1);
const manifest = ref<Manifest | null>(null);
const manifestLoading = ref(true);
const manifestError = ref(false);
let reqSeq = 0;

const tabs = computed<{ key: TabKey; label: string }[]>(() => [
    { key: 'inbox', label: t('My Tasks') },
    { key: 'submitted', label: t('Submitted by Me') },
    { key: 'processed', label: t('Processed by Me') },
]);

const cardTypes = computed<{ key: CardType | 'all'; label: string }[]>(() => [
    { key: 'all', label: t('All Types') },
    { key: 'approval', label: t('Approval Card') },
    { key: 'task', label: t('Task Card') },
    { key: 'confirmation', label: t('Confirmation Card') },
]);

const quickEntries = computed(() => (manifest.value?.quickEntries ?? []).slice(0, 7));

const currentData = computed<PageResult<ApprovalCardItem> | null>(() => {
    if (tab.value === 'inbox') return result.value;
    return outbox.value ? outbox.value[tab.value] : null;
});

const displayItems = computed(() => {
    const data = currentData.value;
    if (!data) return [];
    return filterInboxItems(data.items, cardType.value);
});

const emptyText = computed(() => {
    if (!networkState.online) return t('Offline; the todo list requires a network connection.');
    if (cardType.value !== 'all' && (currentData.value?.items.length ?? 0) > 0) {
        return currentData.value?.hasMore
            ? t('No items of this type in loaded pages; tap Load More to keep searching')
            : t('No items of this type; switch type to view others');
    }
    if (tab.value === 'inbox') return t('No pending items');
    if (tab.value === 'submitted') return t('No items submitted by me');
    return t('No processed items');
});

const totalLabel = computed(() => {
    const data = currentData.value;
    if (!data) return '';
    if (cardType.value === 'all') return t('{0} total', [data.total]);
    return t('Loaded {0} of {1} items for this type', [displayItems.value.length, data.total]);
});

function mergePage<T>(previous: PageResult<T>, incoming: PageResult<T>): PageResult<T> {
    return { ...incoming, items: [...previous.items, ...incoming.items] };
}

function loadErrorText(err: unknown): string {
    if (!networkState.online) return t('Offline; the todo list requires a network connection. Reconnect and retry.');
    return errorMessage(err);
}

async function load(reset = false): Promise<void> {
    const requestId = ++reqSeq;
    if (reset) {
        loading.value = true;
        error.value = '';
        loadMoreError.value = '';
    } else {
        if (loadingMore.value) return;
        loadingMore.value = true;
        loadMoreError.value = '';
    }
    const targetPage = reset ? 1 : page.value + 1;
    if (reset) page.value = 1;
    try {
        if (tab.value === 'inbox') {
            const res = await listInbox({ page: targetPage, perPage: 20 });
            if (requestId !== reqSeq) return;
            result.value = reset || !result.value ? res : mergePage(result.value, res);
            page.value = res.page;
        } else {
            const key = tab.value;
            const res = await listOutbox({ page: targetPage, perPage: 20 });
            if (requestId !== reqSeq) return;
            if (reset || !outbox.value) {
                outbox.value = res;
            } else {
                outbox.value = { ...res, [key]: mergePage(outbox.value[key], res[key]) };
            }
            page.value = res[key].page;
        }
    } catch (err) {
        if (requestId === reqSeq) {
            if (reset) {
                error.value = loadErrorText(err);
            } else {
                loadMoreError.value = loadErrorText(err);
            }
        }
    } finally {
        if (requestId === reqSeq) {
            loading.value = false;
            loadingMore.value = false;
        }
    }
}

async function loadMore(): Promise<void> {
    const data = currentData.value;
    if (!data || !data.hasMore || loadingMore.value || loading.value) return;
    await load(false);
}

function switchTab(next: TabKey): void {
    if (tab.value === next) return;
    tab.value = next;
    void load(true);
}

function refresh(): void {
    void load(true);
    void loadManifest();
}

function openDetail(item: ApprovalCardItem): void {
    void router.push(`/approvals/${encodeURIComponent(item.businessType)}/${item.businessId}?source=${item.source}`);
}

async function loadManifest(): Promise<void> {
    manifestLoading.value = true;
    manifestError.value = false;
    try {
        manifest.value = await getManifest();
    } catch {
        manifestError.value = true;
    } finally {
        manifestLoading.value = false;
    }
}

onMounted(() => {
    void load(true);
    void loadManifest();
});
</script>

<template>
    <div>
        <div class="row-between" style="margin: 2px 2px 10px">
            <div>
                <h2 class="page-title" style="margin: 0">{{ t('Todo Workbench') }}</h2>
                <p class="muted small">{{ displayName }}{{ t(', hello') }}</p>
            </div>
            <button type="button" class="btn btn-secondary btn-sm" :disabled="loading" @click="refresh">
                {{ loading ? t('Refreshing…') : t('Refresh') }}
            </button>
        </div>

        <div class="section-title">
            <span>{{ t('Quick Entry') }}</span>
            <button v-if="manifestError" type="button" class="link-btn" @click="loadManifest">{{ t('Reload') }}</button>
        </div>
        <div class="quick-grid">
            <RouterLink to="/scan" class="quick-entry">
                <span class="icon" aria-hidden="true">▣</span>
                <span>{{ t('Scan / Supplement') }}</span>
            </RouterLink>
            <RouterLink
                v-for="entry in quickEntries"
                :key="entry.code"
                :to="`/forms/${encodeURIComponent(entry.code)}`"
                class="quick-entry"
            >
                <span class="icon" aria-hidden="true">＋</span>
                <span>{{ entry.label }}</span>
            </RouterLink>
            <div v-if="manifestLoading && quickEntries.length === 0" class="quick-entry" aria-hidden="true">
                <span class="icon">…</span>
                <span>{{ t('Loading') }}</span>
            </div>
        </div>

        <div class="section-title">
            <span>{{ t('My Items') }}</span>
            <small v-if="currentData">{{ totalLabel }}</small>
        </div>

        <div class="tabs" role="tablist" :aria-label="t('Category')">
            <button
                v-for="item in tabs"
                :key="item.key"
                type="button"
                role="tab"
                class="tab"
                :class="{ active: tab === item.key }"
                :aria-selected="tab === item.key"
                @click="switchTab(item.key)"
            >
                {{ item.label }}
            </button>
        </div>

        <div class="filter-chips" role="group" :aria-label="t('Card type filter')">
            <button
                v-for="item in cardTypes"
                :key="item.key"
                type="button"
                class="filter-chip"
                :class="{ active: cardType === item.key }"
                :aria-pressed="cardType === item.key"
                @click="cardType = item.key"
            >
                {{ item.label }}
            </button>
        </div>

        <StateBlock
            :loading="loading"
            :error="error"
            :empty="!loading && !error && displayItems.length === 0"
            :empty-text="emptyText"
            :loading-text="t('Loading todos…')"
            @retry="load(true)"
        >
            <ApprovalCard
                v-for="item in displayItems"
                :key="`${item.source}-${item.id}`"
                :item="item"
                :timezone="timezone"
                @open="openDetail"
            />
            <p v-if="loadMoreError" class="banner banner-danger" role="alert" style="margin: 10px 0 0">
                {{ loadMoreError }}
                <button type="button" class="link-btn" @click="loadMore">{{ t('Retry') }}</button>
            </p>
            <div v-if="currentData && currentData.hasMore" style="text-align: center; margin: 12px 0">
                <button type="button" class="btn btn-secondary" :disabled="loadingMore" @click="loadMore">
                    {{ loadingMore ? t('Loading…') : t('Load More') }}
                </button>
            </div>
            <p v-if="currentData" class="muted small" style="text-align: center; margin: 8px 0 4px">
                {{ t('Page') }} {{ currentData.page }} / {{ currentData.lastPage }} {{ t('page') }}
            </p>
        </StateBlock>
    </div>
</template>
