<script setup lang="ts">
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

const tabs: { key: TabKey; label: string }[] = [
    { key: 'inbox', label: '待我处理' },
    { key: 'submitted', label: '我提交的' },
    { key: 'processed', label: '我已处理' },
];

const cardTypes: { key: CardType | 'all'; label: string }[] = [
    { key: 'all', label: '全部类型' },
    { key: 'approval', label: '审批卡' },
    { key: 'task', label: '任务卡' },
    { key: 'confirmation', label: '确认卡' },
];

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
    if (!networkState.online) return '当前处于离线状态，待办列表需要联网获取';
    if (cardType.value !== 'all' && (currentData.value?.items.length ?? 0) > 0) {
        return currentData.value?.hasMore
            ? '当前已加载页中暂无该类型，请点击“加载更多”继续查找'
            : '当前类型下暂无事项，可切换类型查看';
    }
    if (tab.value === 'inbox') return '暂无待处理事项';
    if (tab.value === 'submitted') return '暂无我提交的事项';
    return '暂无已处理事项';
});

const totalLabel = computed(() => {
    const data = currentData.value;
    if (!data) return '';
    if (cardType.value === 'all') return `共 ${data.total} 条`;
    return `当前类型已加载 ${displayItems.value.length} 条 / 共 ${data.total} 条`;
});

function mergePage<T>(previous: PageResult<T>, incoming: PageResult<T>): PageResult<T> {
    return { ...incoming, items: [...previous.items, ...incoming.items] };
}

function loadErrorText(err: unknown): string {
    if (!networkState.online) return '当前处于离线状态，待办列表需要联网获取，请联网后重试';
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
                <h2 class="page-title" style="margin: 0">待办工作台</h2>
                <p class="muted small">{{ displayName }}，你好</p>
            </div>
            <button type="button" class="btn btn-secondary btn-sm" :disabled="loading" @click="refresh">
                {{ loading ? '刷新中…' : '刷新' }}
            </button>
        </div>

        <div class="section-title">
            <span>快捷入口</span>
            <button v-if="manifestError" type="button" class="link-btn" @click="loadManifest">重新加载</button>
        </div>
        <div class="quick-grid">
            <RouterLink to="/scan" class="quick-entry">
                <span class="icon" aria-hidden="true">▣</span>
                <span>扫码 / 补充</span>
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
                <span>加载中</span>
            </div>
        </div>

        <div class="section-title">
            <span>我的事项</span>
            <small v-if="currentData">{{ totalLabel }}</small>
        </div>

        <div class="tabs" role="tablist" aria-label="事项分类">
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

        <div class="filter-chips" role="group" aria-label="卡片类型筛选">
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
            loading-text="正在加载待办…"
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
                <button type="button" class="link-btn" @click="loadMore">重试</button>
            </p>
            <div v-if="currentData && currentData.hasMore" style="text-align: center; margin: 12px 0">
                <button type="button" class="btn btn-secondary" :disabled="loadingMore" @click="loadMore">
                    {{ loadingMore ? '加载中…' : '加载更多' }}
                </button>
            </div>
            <p v-if="currentData" class="muted small" style="text-align: center; margin: 8px 0 4px">
                第 {{ currentData.page }} / {{ currentData.lastPage }} 页
            </p>
        </StateBlock>
    </div>
</template>
