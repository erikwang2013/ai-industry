<script setup lang="ts">
import { t } from '../lib/i18n';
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
const confirmDraftKey = ref<string | null>(null);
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
    toast.success(t('Code recognized'));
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

function draftKey(formCode: string, recordId: number | null): string {
    return `${formCode}:${recordId ?? 'new'}`;
}

function deleteDraft(formCode: string, recordId: number | null): void {
    confirmDraftKey.value = null;
    clearDraft(scope.value, formCode, recordId);
    draftTick.value += 1;
    toast.info(t('Draft deleted'));
}

function modifyQueued(item: { id: string; formCode: string; recordId: number | null }): void {
    // The draft still holds the editable values; drop the queued copy so resubmission cannot double-submit.
    removeQueuedItem(scope.value, item.id);
    openDraft(item.formCode, item.recordId);
}

function confirmDeleteQueued(id: string): void {
    removeQueuedItem(scope.value, id);
    confirmDeleteId.value = null;
    toast.info(t('Offline queue item deleted'));
}

async function retryOne(id: string): Promise<void> {
    if (retryingId.value !== null) return;
    retryingId.value = id;
    try {
        const summary = await retryQueuedItem(scope.value, id);
        const remaining = loadQueue(scope.value).find((item) => item.id === id);
        if (!remaining && summary.succeeded > 0) {
            toast.success(t('Submitted'));
        } else if (remaining?.status === 'failed') {
            toast.error(remaining.lastError || t('Submission failed; open it, edit and resubmit'));
        } else if (summary.stopped === 'offline' || summary.stopped === 'network' || !networkState.online) {
            toast.error(t('Network still unavailable; kept in the offline queue'));
        }
    } finally {
        retryingId.value = null;
    }
}

async function retryAll(): Promise<void> {
    if (retryingAll.value) return;
    if (!networkState.online) {
        toast.error(t('Offline; reconnect and retry.'));
        return;
    }
    retryingAll.value = true;
    try {
        const summary = await flushQueue(scope.value, { includeFailed: true });
        if (summary.succeeded > 0) toast.success(t('Submitted {0} successfully', [summary.succeeded]));
        if (summary.failed > 0) toast.error(t('{0} still failed; open and edit before resubmitting', [summary.failed]));
        if (summary.stopped === 'network') toast.error(t('Network still unstable; remaining items stay in the offline queue'));
    } finally {
        retryingAll.value = false;
    }
}

function fieldErrorSummary(fieldErrors?: Record<string, string[]>): string[] {
    if (!fieldErrors) return [];
    return Object.entries(fieldErrors).slice(0, 3).map(([key, list]) => t('{0}: {1}', [key, list[0] ?? t('Validation failed')]));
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
            {{ t('Scan or photograph on-site barcodes / QR codes to bring codes into dynamic forms; you can also upload supplemental files, restore drafts or process offline submissions.') }}
        </p>

        <ScannerPanel @detected="onDetected" />

        <!-- scan result -->
        <div v-if="scanCode" class="card" style="margin-top: 12px">
            <div class="section-title" style="margin-top: 0">
                <span>{{ t('Scan Result') }}</span>
                <button type="button" class="link-btn" @click="clearScan">{{ t('Rescan') }}</button>
            </div>
            <div class="row row-wrap" style="margin-bottom: 10px">
                <span class="chip chip-primary">{{ scanSource === 'url' ? t('QR Code Link') : t('Code') }}</span>
                <strong style="word-break: break-all">{{ scanCode }}</strong>
            </div>

            <div v-if="manifestError" class="banner banner-warning" role="alert">
                <span>{{ t('Failed to load form entries; cannot select a target form.') }}</span>
                <button type="button" class="link-btn" @click="loadManifest">{{ t('Retry') }}</button>
            </div>
            <template v-else>
                <div class="form-group">
                    <label class="form-label" for="scan-target-form">{{ t('Select a form to fill') }}</label>
                    <select id="scan-target-form" v-model="selectedForm" class="select" :disabled="manifestLoading || formOptions.length === 0">
                        <option v-if="manifestLoading" value="">{{ t('Loading…') }}</option>
                        <option v-for="form in formOptions" :key="form.code" :value="form.code">{{ form.name }}</option>
                    </select>
                </div>
                <p class="field-help" style="margin-bottom: 10px">
                    {{ t('After opening the form, the system automatically uses this code to query lookup fields for matching; if no match is found a hint is shown, and you can also fill code-type fields.') }}
                </p>
                <button type="button" class="btn btn-primary btn-block" :disabled="selectedForm === '' || manifestLoading" @click="openFormWithScan">
                    {{ t('Fill the form with this code') }}
                </button>
            </template>
        </div>

        <!-- supplement upload -->
        <div class="section-title">
            <span>{{ t('Supplemental Files / On-site Photos') }}</span>
            <small>{{ t('On-site Supplement') }}</small>
        </div>
        <div class="card">
            <div v-if="manifestError" class="banner banner-warning" style="margin-bottom: 10px">
                <span>{{ t('Failed to load business types') }}</span>
                <button type="button" class="link-btn" @click="loadManifest">{{ t('Retry') }}</button>
            </div>
            <div class="form-group">
                <label class="form-label" for="supp-type">{{ t('Business Type') }}</label>
                <select id="supp-type" v-model="supplementType" class="select" :disabled="manifestLoading || supplementTargets.length === 0">
                    <option v-if="supplementTargets.length === 0" value="">{{ t('No business types available') }}</option>
                    <option v-for="target in supplementTargets" :key="target" :value="target">{{ entityLabels[target] ?? formNames[target] ?? target }}</option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="supp-id">{{ t('Business Record ID') }}</label>
                <input
                    id="supp-id"
                    v-model="supplementId"
                    class="input"
                    type="number"
                    inputmode="numeric"
                    min="1"
                    step="1"
                    :placeholder="t('Please enter the record ID to attach files to')"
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
            <p v-else class="field-help">{{ t('Select a business type and enter a valid record ID before taking photos or choosing files.') }}</p>

            <div v-if="supplementIds.length > 0" class="attach-list">
                <div v-for="id in supplementIds" :key="id" class="attach-item">
                    <span class="name">{{ t('Uploaded attachment #') }}{{ id }}({{ supplementType }} #{{ supplementIdNum }})</span>
                    <button type="button" class="link-btn" :disabled="downloadingId === id" @click="downloadSupplement(id)">
                        {{ downloadingId === id ? t('Downloading…') : t('Download') }}
                    </button>
                </div>
                <button type="button" class="link-btn" style="align-self: flex-start" @click="supplementIds = []; supplementId = ''">
                    {{ t('Clear This Upload') }}
                </button>
            </div>
        </div>

        <!-- offline queue -->
        <div class="section-title">
            <span>{{ t('Offline Pending') }}</span>
            <small v-if="queueItems.length > 0">{{ queuePendingCount }} {{ t('Pending ·') }} {{ queueFailedCount }} {{ t('Failed') }}</small>
        </div>
        <div v-if="queueItems.length === 0" class="card muted small">{{ t('No offline pending submissions. Forms submitted offline appear here automatically.') }}</div>
        <template v-else>
            <div v-if="queuePendingCount > 0" class="btn-row" style="margin-bottom: 8px">
                <button type="button" class="btn btn-secondary btn-sm" :disabled="retryingAll || !networkState.online" @click="retryAll">
                    {{ retryingAll ? t('Submitting…') : networkState.online ? t('Retry All') : t('Offline; retry when online') }}
                </button>
            </div>
            <div v-for="item in queueItems" :key="item.id" class="queue-item">
                <div class="row-between" style="align-items: flex-start">
                    <strong style="font-size: 14px">{{ labelForForm(item.formCode) }}</strong>
                    <span class="chip" :class="item.status === 'failed' ? 'chip-danger' : 'chip-warning'">
                        {{ item.status === 'failed' ? t('Submission Failed') : t('Pending') }}
                    </span>
                </div>
                <p class="muted small" style="margin-top: 4px">
                    {{ item.recordId ? t('Record #{0}', [item.recordId]) : t('New Record') }} {{ t('· Saved at') }} {{ timeText(item.createdAt) }} {{ t('· Attempts:') }} {{ item.attempts }} {{ t('runs') }}
                </p>
                <p v-if="item.lastError" class="field-error" role="alert" style="margin-top: 6px">{{ item.lastError }}</p>
                <ul v-if="item.status === 'failed' && fieldErrorSummary(item.fieldErrors).length > 0" class="field-error" style="margin: 4px 0 0; padding-left: 18px">
                    <li v-for="line in fieldErrorSummary(item.fieldErrors)" :key="line">{{ line }}</li>
                </ul>
                <div class="row row-wrap" style="margin-top: 8px">
                    <button type="button" class="btn btn-primary btn-sm" :disabled="retryingId === item.id || !networkState.online" @click="retryOne(item.id)">
                        {{ retryingId === item.id ? t('Submitting…') : t('Retry') }}
                    </button>
                    <button type="button" class="btn btn-secondary btn-sm" @click="modifyQueued(item)">{{ t('Edit') }}</button>
                    <template v-if="confirmDeleteId === item.id">
                        <button type="button" class="btn btn-danger btn-sm" @click="confirmDeleteQueued(item.id)">{{ t('Confirm Delete') }}</button>
                        <button type="button" class="btn btn-secondary btn-sm" @click="confirmDeleteId = null">{{ t('Cancel') }}</button>
                    </template>
                    <button v-else type="button" class="btn btn-danger-outline btn-sm" @click="confirmDeleteId = item.id">{{ t('Delete') }}</button>
                </div>
            </div>
        </template>

        <!-- local drafts -->
        <div class="section-title">
            <span>{{ t('Local Drafts') }}</span>
            <small v-if="localDrafts.length > 0">{{ localDrafts.length }} {{ t(' drafts') }}</small>
        </div>
        <div v-if="localDrafts.length === 0" class="card muted small">{{ t('No local drafts. Drafts save automatically while filling forms and clear after successful submission.') }}</div>
        <div v-for="draft in localDrafts" :key="draft.key" class="queue-item">
            <div class="row-between">
                <strong style="font-size: 14px">{{ draft.formLabel }}</strong>
                <span class="chip chip-primary">{{ t('Draft') }}</span>
            </div>
            <p class="muted small" style="margin-top: 4px">
                {{ draft.recordId ? t('Record #{0}', [draft.recordId]) : t('New Record') }} {{ t('· Saved at') }} {{ timeText(draft.savedAt) }}
            </p>
            <div class="row row-wrap" style="margin-top: 8px">
                <button type="button" class="btn btn-primary btn-sm" @click="openDraft(draft.formCode, draft.recordId)">{{ t('Continue Filling') }}</button>
                <template v-if="confirmDraftKey === draftKey(draft.formCode, draft.recordId)">
                    <button type="button" class="btn btn-danger btn-sm" @click="deleteDraft(draft.formCode, draft.recordId)">{{ t('Confirm Delete') }}</button>
                    <button type="button" class="btn btn-secondary btn-sm" @click="confirmDraftKey = null">{{ t('Cancel') }}</button>
                </template>
                <button v-else type="button" class="btn btn-danger-outline btn-sm" @click="confirmDraftKey = draftKey(draft.formCode, draft.recordId)">{{ t('Delete Draft') }}</button>
            </div>
        </div>
    </div>
</template>
