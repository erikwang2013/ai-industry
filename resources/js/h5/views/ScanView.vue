<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AttachmentUpload from '../components/AttachmentUpload.vue';
import ScannerPanel from '../components/ScannerPanel.vue';
import { auth } from '../lib/auth';
import { parseScanInput } from '../lib/barcode';
import { getManifest, type Manifest } from '../lib/business';
import { downloadAttachment } from '../lib/download';
import { flushQueue, networkState, queueRevision, removeQueuedItem, retryQueuedItem } from '../lib/offline';
import { clearDraft, listDrafts, loadQueue } from '../lib/storage';
import { toast } from '../lib/toast';
import { errorMessage, formatDateTime } from '../lib/util';

const route = useRoute();
const router = useRouter();
const scope = computed(() => auth.scope.value);
const timezone = auth.timezone;

const manifest = ref<Manifest | null>(null);
const manifestLoading = ref(true);
const manifestError = ref(false);

const scanCode = ref('');
const scanSource = ref<'url' | 'text'>('text');
const selectedForm = ref('');
const retryingId = ref<string | null>(null);
const retryingAll = ref(false);
const confirmDeleteId = ref<string | null>(null);
const draftTick = ref(0);

const supplementType = ref('');
const supplementId = ref('');
const supplementIds = ref<number[]>([]);
const downloadingId = ref<number | null>(null);

const formNames = computed<Record<string, string>>(() => {
    const map: Record<string, string> = {};
    for (const form of manifest.value?.forms ?? []) map[form.code] = form.name;
    return map;
});

const formOptions = computed(() => manifest.value?.forms ?? []);

const entityLabels = computed<Record<string, string>>(() => {
    const map: Record<string, string> = {};
    for (const form of manifest.value?.forms ?? []) {
        if (form.entity && !map[form.entity]) map[form.entity] = form.name;
    }
    return map;
});

const supplementTargets = computed(() => {
    const entities = new Set<string>();
    for (const form of manifest.value?.forms ?? []) {
        if (form.entity) entities.add(form.entity);
    }
    if (entities.size === 0) {
        for (const form of manifest.value?.forms ?? []) entities.add(form.code);
    }
    return [...entities];
});

const supplementIdNum = computed(() => {
    const value = Number(supplementId.value);
    return Number.isInteger(value) && value > 0 ? value : 0;
});

const localDrafts = computed(() => {
    void draftTick.value;
    void queueRevision.value;
    return listDrafts(scope.value, formNames.value);
});

const queueItems = computed(() => {
    void queueRevision.value;
    return loadQueue(scope.value);
});

const queueFailedCount = computed(() => queueItems.value.filter((item) => item.status === 'failed').length);
const queuePendingCount = computed(() => queueItems.value.length - queueFailedCount.value);

function labelForForm(code: string): string {
    return formNames.value[code] ?? code;
}

function timeText(value: number | string): string {
    const iso = typeof value === 'number' ? new Date(value).toISOString() : value;
    return formatDateTime(iso, timezone.value) || '—';
}

async function loadManifest(): Promise<void> {
    manifestLoading.value = true;
    manifestError.value = false;
    try {
        manifest.value = await getManifest();
        const queryForm = typeof route.query.form === 'string' ? route.query.form : '';
        const preferred = (queryForm && manifest.value.forms.some((form) => form.code === queryForm))
            ? queryForm
            : (manifest.value.quickEntries[0]?.code ?? manifest.value.forms[0]?.code ?? '');
        if (selectedForm.value === '' || !manifest.value.forms.some((form) => form.code === selectedForm.value)) {
            selectedForm.value = preferred;
        }
        if (supplementType.value === '' && supplementTargets.value.length > 0) {
            supplementType.value = supplementTargets.value[0];
        }
    } catch {
        manifestError.value = true;
    } finally {
        manifestLoading.value = false;
    }
}

function onDetected(code: string): void {
    scanCode.value = code;
    scanSource.value = parseScanInput(code).source;
    toast.success('已识别编码');
}

function openFormWithScan(): void {
    if (scanCode.value === '' || selectedForm.value === '') return;
    void router.push(`/forms/${encodeURIComponent(selectedForm.value)}?scan_value=${encodeURIComponent(scanCode.value)}`);
}

function clearScan(): void {
    scanCode.value = '';
}

function openDraft(formCode: string, recordId: number | null): void {
    void router.push(`/forms/${encodeURIComponent(formCode)}${recordId ? `?record_id=${recordId}` : ''}`);
}

function deleteDraft(formCode: string, recordId: number | null): void {
    clearDraft(scope.value, formCode, recordId);
    draftTick.value += 1;
    toast.info('草稿已删除');
}

function modifyQueued(item: { id: string; formCode: string; recordId: number | null }): void {
    // The draft still holds the editable values; drop the queued copy so resubmission cannot double-submit.
    removeQueuedItem(scope.value, item.id);
    openDraft(item.formCode, item.recordId);
}

function confirmDeleteQueued(id: string): void {
    removeQueuedItem(scope.value, id);
    confirmDeleteId.value = null;
    toast.info('已删除离线队列项');
}

async function retryOne(id: string): Promise<void> {
    if (retryingId.value !== null) return;
    retryingId.value = id;
    try {
        const summary = await retryQueuedItem(scope.value, id);
        const remaining = loadQueue(scope.value).find((item) => item.id === id);
        if (!remaining && summary.succeeded > 0) {
            toast.success('提交成功');
        } else if (remaining?.status === 'failed') {
            toast.error(remaining.lastError || '提交失败，请打开修改后重新提交');
        } else if (summary.stopped === 'offline' || summary.stopped === 'network' || !networkState.online) {
            toast.error('网络仍不可用，已保留在离线队列');
        }
    } finally {
        retryingId.value = null;
    }
}

async function retryAll(): Promise<void> {
    if (retryingAll.value) return;
    if (!networkState.online) {
        toast.error('当前处于离线状态，请联网后重试');
        return;
    }
    retryingAll.value = true;
    try {
        const summary = await flushQueue(scope.value, { includeFailed: true });
        if (summary.succeeded > 0) toast.success(`已成功提交 ${summary.succeeded} 条`);
        if (summary.failed > 0) toast.error(`${summary.failed} 条仍未通过，请打开修改后重新提交`);
        if (summary.stopped === 'network') toast.error('网络仍不稳定，其余事项已保留在离线队列');
    } finally {
        retryingAll.value = false;
    }
}

function fieldErrorSummary(fieldErrors?: Record<string, string[]>): string[] {
    if (!fieldErrors) return [];
    return Object.entries(fieldErrors).slice(0, 3).map(([key, list]) => `${key}：${list[0] ?? '校验未通过'}`);
}

async function downloadSupplement(id: number): Promise<void> {
    if (downloadingId.value !== null) return;
    downloadingId.value = id;
    try {
        await downloadAttachment(id, `attachment-${id}`);
    } catch (err) {
        toast.error(errorMessage(err));
    } finally {
        downloadingId.value = null;
    }
}

onMounted(() => {
    void loadManifest();
});
</script>

<template>
    <div>
        <p class="muted small" style="margin: 0 2px 10px">
            扫描或拍摄现场条码 / 二维码，将编码带入动态表单；也可上传补充材料、恢复草稿或处理离线待提交项。
        </p>

        <ScannerPanel @detected="onDetected" />

        <!-- scan result -->
        <div v-if="scanCode" class="card" style="margin-top: 12px">
            <div class="section-title" style="margin-top: 0">
                <span>扫码结果</span>
                <button type="button" class="link-btn" @click="clearScan">重新扫描</button>
            </div>
            <div class="row row-wrap" style="margin-bottom: 10px">
                <span class="chip chip-primary">{{ scanSource === 'url' ? '二维码链接' : '编码' }}</span>
                <strong style="word-break: break-all">{{ scanCode }}</strong>
            </div>

            <div v-if="manifestError" class="banner banner-warning" role="alert">
                <span>表单入口加载失败，无法选择目标表单。</span>
                <button type="button" class="link-btn" @click="loadManifest">重试</button>
            </div>
            <template v-else>
                <div class="form-group">
                    <label class="form-label" for="scan-target-form">选择要填写的表单</label>
                    <select id="scan-target-form" v-model="selectedForm" class="select" :disabled="manifestLoading || formOptions.length === 0">
                        <option v-if="manifestLoading" value="">加载中…</option>
                        <option v-for="form in formOptions" :key="form.code" :value="form.code">{{ form.name }}</option>
                    </select>
                </div>
                <p class="field-help" style="margin-bottom: 10px">
                    打开表单后，系统会自动用该编码查询引用字段（lookup）进行比对匹配；未匹配到时会给出提示，也可填入编号类字段。
                </p>
                <button type="button" class="btn btn-primary btn-block" :disabled="selectedForm === '' || manifestLoading" @click="openFormWithScan">
                    用该编码填写表单
                </button>
            </template>
        </div>

        <!-- supplement upload -->
        <div class="section-title">
            <span>补充材料 / 现场拍照</span>
            <small>现场补充</small>
        </div>
        <div class="card">
            <div v-if="manifestError" class="banner banner-warning" style="margin-bottom: 10px">
                <span>业务类型加载失败</span>
                <button type="button" class="link-btn" @click="loadManifest">重试</button>
            </div>
            <div class="form-group">
                <label class="form-label" for="supp-type">业务类型</label>
                <select id="supp-type" v-model="supplementType" class="select" :disabled="manifestLoading || supplementTargets.length === 0">
                    <option v-if="supplementTargets.length === 0" value="">暂无可选业务类型</option>
                    <option v-for="target in supplementTargets" :key="target" :value="target">{{ entityLabels[target] ?? formNames[target] ?? target }}</option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="supp-id">业务单据编号</label>
                <input
                    id="supp-id"
                    v-model="supplementId"
                    class="input"
                    type="number"
                    inputmode="numeric"
                    min="1"
                    step="1"
                    placeholder="请输入要补充材料的单据 ID"
                />
            </div>
            <AttachmentUpload
                v-if="supplementIdNum > 0 && supplementType !== ''"
                v-model="supplementIds"
                :business-type="supplementType"
                :business-id="supplementIdNum"
                field-code="supplement"
                :multiple="true"
                @error="toast.error($event)"
            />
            <p v-else class="field-help">请先选择业务类型并填写有效的单据编号，再拍照或选择文件上传补充材料。</p>

            <div v-if="supplementIds.length > 0" class="attach-list">
                <div v-for="id in supplementIds" :key="id" class="attach-item">
                    <span class="name">已上传附件 #{{ id }}（{{ supplementType }} #{{ supplementIdNum }}）</span>
                    <button type="button" class="link-btn" :disabled="downloadingId === id" @click="downloadSupplement(id)">
                        {{ downloadingId === id ? '下载中…' : '下载' }}
                    </button>
                </div>
                <button type="button" class="link-btn" style="align-self: flex-start" @click="supplementIds = []; supplementId = ''">
                    清空本次上传
                </button>
            </div>
        </div>

        <!-- offline queue -->
        <div class="section-title">
            <span>离线待提交</span>
            <small v-if="queueItems.length > 0">{{ queuePendingCount }} 待提交 · {{ queueFailedCount }} 失败</small>
        </div>
        <div v-if="queueItems.length === 0" class="card muted small">暂无离线待提交项。离线状态下提交的表单会自动出现在这里。</div>
        <template v-else>
            <div v-if="queuePendingCount > 0" class="btn-row" style="margin-bottom: 8px">
                <button type="button" class="btn btn-secondary btn-sm" :disabled="retryingAll || !networkState.online" @click="retryAll">
                    {{ retryingAll ? '提交中…' : networkState.online ? '全部重试' : '离线中，联网后可重试' }}
                </button>
            </div>
            <div v-for="item in queueItems" :key="item.id" class="queue-item">
                <div class="row-between" style="align-items: flex-start">
                    <strong style="font-size: 14px">{{ labelForForm(item.formCode) }}</strong>
                    <span class="chip" :class="item.status === 'failed' ? 'chip-danger' : 'chip-warning'">
                        {{ item.status === 'failed' ? '提交失败' : '待提交' }}
                    </span>
                </div>
                <p class="muted small" style="margin-top: 4px">
                    {{ item.recordId ? `单据 #${item.recordId}` : '新建单据' }} · 保存于 {{ timeText(item.createdAt) }} · 已尝试 {{ item.attempts }} 次
                </p>
                <p v-if="item.lastError" class="field-error" role="alert" style="margin-top: 6px">{{ item.lastError }}</p>
                <ul v-if="item.status === 'failed' && fieldErrorSummary(item.fieldErrors).length > 0" class="field-error" style="margin: 4px 0 0; padding-left: 18px">
                    <li v-for="line in fieldErrorSummary(item.fieldErrors)" :key="line">{{ line }}</li>
                </ul>
                <div class="row row-wrap" style="margin-top: 8px">
                    <button type="button" class="btn btn-primary btn-sm" :disabled="retryingId === item.id || !networkState.online" @click="retryOne(item.id)">
                        {{ retryingId === item.id ? '提交中…' : '重试' }}
                    </button>
                    <button type="button" class="btn btn-secondary btn-sm" @click="modifyQueued(item)">去修改</button>
                    <template v-if="confirmDeleteId === item.id">
                        <button type="button" class="btn btn-danger btn-sm" @click="confirmDeleteQueued(item.id)">确认删除</button>
                        <button type="button" class="btn btn-secondary btn-sm" @click="confirmDeleteId = null">取消</button>
                    </template>
                    <button v-else type="button" class="btn btn-danger-outline btn-sm" @click="confirmDeleteId = item.id">删除</button>
                </div>
            </div>
        </template>

        <!-- local drafts -->
        <div class="section-title">
            <span>本地草稿</span>
            <small v-if="localDrafts.length > 0">{{ localDrafts.length }} 份</small>
        </div>
        <div v-if="localDrafts.length === 0" class="card muted small">暂无本地草稿。填写表单时会自动保存草稿，提交成功后自动清除。</div>
        <div v-for="draft in localDrafts" :key="draft.key" class="queue-item">
            <div class="row-between">
                <strong style="font-size: 14px">{{ draft.formLabel }}</strong>
                <span class="chip chip-primary">草稿</span>
            </div>
            <p class="muted small" style="margin-top: 4px">
                {{ draft.recordId ? `单据 #${draft.recordId}` : '新建单据' }} · 保存于 {{ timeText(draft.savedAt) }}
            </p>
            <div class="row row-wrap" style="margin-top: 8px">
                <button type="button" class="btn btn-primary btn-sm" @click="openDraft(draft.formCode, draft.recordId)">继续填写</button>
                <button type="button" class="btn btn-danger-outline btn-sm" @click="deleteDraft(draft.formCode, draft.recordId)">删除草稿</button>
            </div>
        </div>
    </div>
</template>
