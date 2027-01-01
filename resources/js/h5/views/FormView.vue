<script setup lang="ts">
import { t } from '../lib/i18n';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import FormRenderer from '../components/FormRenderer.vue';
import StateBlock from '../components/StateBlock.vue';
import { auth } from '../lib/auth';
import {
    buildSubmitBody,
    executeEntityAction,
    getFormSchema,
    lookupEntity,
    submitForm,
    type SubmitResult,
} from '../lib/business';
import {
    isFieldVisible,
    normalizeAttachmentValue,
    validateForm,
    type FormField,
    type FormSchema,
} from '../lib/form';
import { ApiError, newId, normalizeFieldErrors } from '../lib/http';
import {
    enqueueOfflineSubmission,
    flushState,
    networkState,
    removeQueuedItem,
    retryQueuedItem,
} from '../lib/offline';
import { clearDraft, loadDraft, loadQueue, saveDraft } from '../lib/storage';
import { toast } from '../lib/toast';
import { errorMessage, formatDateTime, internalPathFromUrl, safeInternalPath } from '../lib/util';

interface SuccessState {
    kind: 'submitted' | 'queued';
    message: string;
    recordId: number | null;
    version: number | null;
    allowedActions: { code: string; label: string; url?: string }[];
    redirect: string | null;
    queueItemId: string | null;
}

const route = useRoute();
const router = useRouter();
const scope = computed(() => auth.scope.value);
const timezone = auth.timezone;
const formCode = computed(() => String(route.params.code ?? ''));
const routeRecordId = computed(() => {
    const value = Number(route.query.record_id);
    return Number.isInteger(value) && value > 0 ? value : null;
});

const schema = ref<FormSchema | null>(null);
const values = ref<Record<string, unknown>>({});
const initialValues = ref<Record<string, unknown>>({});
const errors = ref<Record<string, string[]>>({});
const loading = ref(true);
const loadError = ref('');
const generalError = ref('');
const submitting = ref(false);
const submittingAction = ref('');
const uploading = ref(false);
const draftRestoredAt = ref<number | null>(null);
const draftSavedAt = ref<number | null>(null);
const scanNotice = ref<{ type: 'success' | 'warning'; text: string } | null>(null);
const successState = ref<SuccessState | null>(null);
const actionBusy = ref('');
const renderer = ref<InstanceType<typeof FormRenderer> | null>(null);

let ready = false;
let saveTimer: number | null = null;
let pendingKey = '';
let retrying = false;

const businessType = computed(() => schema.value?.entity || schema.value?.code || formCode.value);

function clock(ts: number): string {
    const d = new Date(ts);
    return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}:${String(d.getSeconds()).padStart(2, '0')}`;
}

function resolveInternalRedirect(raw: unknown): string | null {
    return safeInternalPath(raw) ?? internalPathFromUrl(raw);
}

/* --------------------------------- scan prefill ---------------------------- */

async function applyScanQuery(sch: FormSchema, current: Record<string, unknown>): Promise<Record<string, unknown>> {
    const rawValue = typeof route.query.scan_value === 'string' ? route.query.scan_value.trim() : '';
    if (rawValue === '') return current;
    const scanField = typeof route.query.scan_field === 'string' ? route.query.scan_field : '';
    const next: Record<string, unknown> = { ...current };

    const isLookupField = (field: FormField): boolean => (
        !field.readonly && !field.system && !field.computed
        && (field.type === 'reference' || field.component === 'remote_select' || field.component === 'user_select')
    );

    const tryLookup = async (field: FormField): Promise<'matched' | 'no_match' | 'error'> => {
        const entity = field.ref || field.scope || '';
        if (entity === '') {
            scanNotice.value = { type: 'warning', text: t('Field "{0}" has no lookup data source; please fill manually', [field.label]) };
            return 'no_match';
        }
        try {
            const page = await lookupEntity(entity, rawValue, 1, 10);
            const exact = page.items.find((option) => option.label === rawValue || String(option.id) === rawValue)
                ?? (page.items.length === 1 ? page.items[0] : null);
            if (exact) {
                next[field.key] = exact.id;
                scanNotice.value = { type: 'success', text: t('Scan matched {0}: {1} (#{2})', [field.label, exact.label, exact.id]) };
                return 'matched';
            }
            scanNotice.value = { type: 'warning', text: t('Scan result "{0}" did not match {1}; search and select manually or rescan', [rawValue, field.label]) };
            return 'no_match';
        } catch (err) {
            scanNotice.value = { type: 'warning', text: t('Failed to query {0} ({1}); please select manually', [field.label, errorMessage(err)]) };
            return 'error';
        }
    };

    if (scanField !== '' && sch.fields[scanField]) {
        const field = sch.fields[scanField];
        if (field.readonly || field.system || field.computed) {
            scanNotice.value = { type: 'warning', text: t('Field "{0}" is read-only; cannot fill the scan result', [field.label]) };
            return next;
        }
        if (isLookupField(field)) {
            await tryLookup(field);
        } else {
            next[field.key] = rawValue;
            scanNotice.value = { type: 'success', text: t('Filled {0}: {1}', [field.label, rawValue]) };
        }
        return next;
    }

    // Auto-match: compare scanned code against lookup/reference fields first;
    // keep trying remaining reference fields when one does not match.
    for (const key of sch.fieldOrder) {
        const field = sch.fields[key];
        if (!field || !isLookupField(field)) continue;
        if (!(field.ref || field.scope)) continue;
        const outcome = await tryLookup(field);
        if (outcome === 'matched') return next;
    }

    const codePattern = /(code|no|sn|barcode|serial|\u7f16\u53f7|\u7f16\u7801|\u6761\u7801|\u5355\u53f7|\u5e8f\u5217\u53f7)/i;
    const textFields = sch.fieldOrder
        .map((key) => sch.fields[key])
        .filter((field): field is FormField => Boolean(field)
            && !field.readonly && !field.system && !field.computed
            && !['attachment', 'boolean', 'date', 'datetime', 'integer', 'bigint', 'decimal', 'json', 'reference'].includes(field.type));
    const matched = textFields.find((field) => codePattern.test(field.key) || codePattern.test(field.label)) ?? textFields[0];
    if (matched) {
        next[matched.key] = rawValue;
        scanNotice.value = { type: 'success', text: t('Filled {0}: {1}', [matched.label, rawValue]) };
    } else {
        scanNotice.value = { type: 'warning', text: t('Scan result "{0}" did not match any fillable field; please fill manually', [rawValue]) };
    }
    return next;
}

/* ----------------------------------- load ---------------------------------- */

async function load(): Promise<void> {
    loading.value = true;
    loadError.value = '';
    errors.value = {};
    generalError.value = '';
    successState.value = null;
    scanNotice.value = null;
    draftRestoredAt.value = null;
    draftSavedAt.value = null;
    pendingKey = '';
    ready = false;

    const code = formCode.value;
    if (code === '') {
        loading.value = false;
        loadError.value = t('Form code is missing');
        return;
    }

    try {
        const loaded = await getFormSchema(code, routeRecordId.value);
        if (routeRecordId.value && loaded.recordId !== routeRecordId.value) {
            loaded.recordId = routeRecordId.value;
        }

        const base: Record<string, unknown> = {};
        for (const field of Object.values(loaded.fields)) {
            const raw = loaded.values[field.key];
            if (field.type === 'attachment') base[field.key] = normalizeAttachmentValue(raw);
            else base[field.key] = raw === undefined ? null : raw;
        }
        for (const [key, raw] of Object.entries(loaded.values)) {
            if (!(key in base)) base[key] = raw;
        }

        schema.value = loaded;
        initialValues.value = { ...base };

        let current: Record<string, unknown> = { ...base };
        const draft = loadDraft(scope.value, code, loaded.recordId);
        if (draft && Object.keys(draft.values).length > 0) {
            const merged: Record<string, unknown> = { ...current };
            for (const [key, raw] of Object.entries(draft.values)) {
                const field = loaded.fields[key];
                if (!field) continue;
                merged[key] = field.type === 'attachment' ? normalizeAttachmentValue(raw) : raw;
            }
            current = merged;
            draftRestoredAt.value = draft.savedAt;
        }

        current = await applyScanQuery(loaded, current);
        values.value = current;

        loading.value = false;
        await nextTick();
        ready = true;
    } catch (err) {
        loading.value = false;
        loadError.value = !networkState.online
            ? t('Offline and unable to load the form configuration. Reconnect and retry (saved drafts are kept).')
            : errorMessage(err);
    }
}

/* ---------------------------------- drafts --------------------------------- */

function flushDraft(): void {
    if (!ready || !schema.value || successState.value) return;
    saveDraft(scope.value, formCode.value, schema.value.recordId, values.value);
    draftSavedAt.value = Date.now();
}

function handleVisibilityChange(): void {
    if (document.visibilityState === 'hidden') {
        if (saveTimer !== null) {
            window.clearTimeout(saveTimer);
            saveTimer = null;
        }
        flushDraft();
    }
}

watch(values, () => {
    if (!ready || !schema.value || successState.value) return;
    if (saveTimer !== null) window.clearTimeout(saveTimer);
    saveTimer = window.setTimeout(() => {
        saveTimer = null;
        flushDraft();
    }, 500);
}, { deep: true });

function discardDraft(): void {
    if (!schema.value) return;
    clearDraft(scope.value, formCode.value, schema.value.recordId);
    ready = false;
    values.value = { ...initialValues.value };
    errors.value = {};
    generalError.value = '';
    draftRestoredAt.value = null;
    draftSavedAt.value = null;
    void nextTick(() => {
        ready = true;
    });
    toast.info(t('Local draft cleared'));
}

/* ---------------------------------- editing -------------------------------- */

function onFieldChange(next: Record<string, unknown>): void {
    if (pendingKey) {
        const previous = values.value;
        const changed = Object.keys(next).some((key) => next[key] !== previous[key]);
        if (changed) pendingKey = '';
    }
    if (Object.keys(errors.value).length > 0) {
        const nextErrors = { ...errors.value };
        for (const key of Object.keys(next)) {
            if (next[key] !== values.value[key] && nextErrors[key]) delete nextErrors[key];
        }
        errors.value = nextErrors;
    }
    generalError.value = '';
    values.value = next;
}

function onBlurField(key: string): void {
    if (!schema.value || successState.value) return;
    const field = schema.value.fields[key];
    if (!field || field.readonly || field.system || field.computed || !isFieldVisible(field, values.value)) return;
    const result = validateForm(schema.value, values.value);
    const next = { ...errors.value };
    if (result[key] && result[key].length > 0) next[key] = result[key];
    else delete next[key];
    errors.value = next;
}

function validateAll(): boolean {
    if (!schema.value) return false;
    const result = validateForm(schema.value, values.value);
    errors.value = result;
    const invalid = Object.values(result).some((list) => list.length > 0);
    if (invalid) {
        toast.error(t('Check the highlighted fields in the form'));
        void nextTick(() => renderer.value?.focusFirstError(result));
    }
    return !invalid;
}

/* ---------------------------------- submit --------------------------------- */

async function queueOffline(actionCode: string, key: string, customMessage?: string): Promise<void> {
    const sch = schema.value;
    if (!sch) return;
    let payload: Record<string, unknown>;
    try {
        payload = buildSubmitBody(sch, values.value, { action: actionCode, recordId: sch.recordId, version: sch.version });
    } catch (err) {
        generalError.value = errorMessage(err);
        return;
    }
    saveDraft(scope.value, formCode.value, sch.recordId, values.value);
    draftSavedAt.value = Date.now();
    try {
        const item = enqueueOfflineSubmission(scope.value, {
            formCode: formCode.value,
            payload,
            action: actionCode,
            recordId: sch.recordId,
            version: sch.version,
            idempotencyKey: key,
        });
        pendingKey = '';
        successState.value = {
            kind: 'queued',
            message: customMessage || t('No network; saved to the offline submission queue and will auto-submit when online'),
            recordId: sch.recordId,
            version: sch.version,
            allowedActions: [],
            redirect: null,
            queueItemId: item.id,
        };
        draftSavedAt.value = Date.now();
        toast.info(t('Saved to offline queue'));
    } catch (err) {
        generalError.value = errorMessage(err);
    }
}

function handleSubmitError(err: unknown): void {
    if (err instanceof ApiError) {
        if (err.status === 422 || err.code === 'VALIDATION_FAILED') {
            const normalized = normalizeFieldErrors(err.errors);
            const mapped: Record<string, string[]> = {};
            for (const [rawKey, list] of Object.entries(normalized)) {
                const cleanKey = rawKey.replace(/^(data|values|payload)\./, '');
                if (schema.value?.fields[cleanKey]) mapped[cleanKey] = list;
            }
            if (Object.keys(mapped).length > 0) {
                errors.value = { ...errors.value, ...mapped };
                pendingKey = '';
                generalError.value = t('Form validation failed; check the highlighted fields');
                void nextTick(() => renderer.value?.focusFirstError(mapped));
                return;
            }
            generalError.value = errorMessage(err);
            return;
        }
        if (err.code === 'IDEMPOTENCY_IN_PROGRESS' || err.status === 409) {
            generalError.value = t('The previous submission is still in progress; please try again later');
            return;
        }
        if (err.code === 'NETWORK_ERROR' || err.code === 'TIMEOUT' || err.status === 0) {
            generalError.value = t('Network error; submission result unconfirmed. Retry safely (no duplicate submission).');
            return;
        }
        if (err.status >= 500 || err.status === 429) {
            generalError.value = errorMessage(err);
            return;
        }
        generalError.value = errorMessage(err);
        pendingKey = '';
        return;
    }
    generalError.value = errorMessage(err);
    pendingKey = '';
}

async function handleSubmit(actionCode: string): Promise<void> {
    if (!schema.value || submitting.value || uploading.value || successState.value) return;
    generalError.value = '';
    if (!validateAll()) return;

    const sch = schema.value;
    submittingAction.value = actionCode;
    submitting.value = true;
    const key = pendingKey || newId('idem');
    pendingKey = key;

    try {
        if (!networkState.online) {
            await queueOffline(actionCode, key);
            return;
        }

        let result: SubmitResult & { idempotencyKey: string };
        try {
            result = await submitForm(formCode.value, sch, values.value, {
                action: actionCode,
                recordId: sch.recordId,
                version: sch.version,
                idempotencyKey: key,
            });
        } catch (err) {
            if (err instanceof ApiError && (err.code === 'NETWORK_ERROR' || err.code === 'TIMEOUT' || err.status === 0)) {
                await queueOffline(actionCode, key, t('Network error; safely saved to the offline queue (idempotency key kept). Retry now or wait for auto-submit.'));
                return;
            }
            throw err;
        }

        pendingKey = '';
        clearDraft(scope.value, formCode.value, sch.recordId);
        draftSavedAt.value = null;
        draftRestoredAt.value = null;

        const message = result.message || t('Submitted');
        const redirect = resolveInternalRedirect(result.redirect);
        const recordId = result.recordId ?? sch.recordId;
        const rawVersion = result.record?.version;
        const version = typeof rawVersion === 'number' ? rawVersion : (typeof rawVersion === 'string' && rawVersion !== '' && Number.isFinite(Number(rawVersion)) ? Number(rawVersion) : sch.version);
        toast.success(message);
        if (redirect) {
            successState.value = {
                kind: 'submitted',
                message,
                recordId,
                version,
                allowedActions: result.allowedActions,
                redirect,
                queueItemId: null,
            };
            await router.replace(redirect);
            return;
        }
        successState.value = {
            kind: 'submitted',
            message,
            recordId,
            version,
            allowedActions: result.allowedActions,
            redirect: null,
            queueItemId: null,
        };
    } catch (err) {
        handleSubmitError(err);
    } finally {
        submitting.value = false;
        submittingAction.value = '';
    }
}

async function retryQueued(): Promise<void> {
    const state = successState.value;
    if (!state || state.kind !== 'queued' || !state.queueItemId || retrying) return;
    if (flushState.running) {
        toast.info(t('Auto-syncing the offline queue; please wait'));
        return;
    }
    const id = state.queueItemId;
    retrying = true;
    try {
        const summary = await retryQueuedItem(scope.value, id);
        const remaining = loadQueue(scope.value).find((item) => item.id === id);
        if (!remaining && (summary.succeeded > 0 || summary.attempted === 0)) {
            // succeeded here or already auto-flushed by AppShell before this click.
            successState.value = {
                kind: 'submitted',
                message: t('Offline form submitted'),
                recordId: state.recordId,
                version: state.version,
                allowedActions: [],
                redirect: null,
                queueItemId: null,
            };
            toast.success(t('Submitted'));
            return;
        }
        if (remaining && remaining.status === 'failed') {
            removeQueuedItem(scope.value, id);
            const mapped: Record<string, string[]> = {};
            for (const [key, list] of Object.entries(remaining.fieldErrors ?? {})) {
                const cleanKey = key.replace(/^(data|values|payload)\./, '');
                if (schema.value?.fields[cleanKey]) mapped[cleanKey] = list;
            }
            successState.value = null;
            errors.value = mapped;
            generalError.value = remaining.lastError || t('Submission failed; check and resubmit');
            toast.error(t('Submission failed; check the highlighted fields'));
            void nextTick(() => renderer.value?.focusFirstError(mapped));
            return;
        }
        if (!networkState.online || summary.stopped === 'offline' || summary.stopped === 'network') {
            toast.error(t('Network still unavailable; kept in the offline queue'));
        }
    } finally {
        retrying = false;
    }
}

function resetForm(): void {
    if (!schema.value) return;
    clearDraft(scope.value, formCode.value, schema.value.recordId);
    pendingKey = '';
    ready = false;
    errors.value = {};
    generalError.value = '';
    scanNotice.value = null;
    draftRestoredAt.value = null;
    draftSavedAt.value = null;
    successState.value = null;
    values.value = { ...initialValues.value };
    void nextTick(() => {
        ready = true;
    });
}

function goTodos(): void {
    void router.push('/todos');
}

async function openAllowedAction(action: { code: string; label: string; url?: string }): Promise<void> {
    const target = action.url ? resolveInternalRedirect(action.url) : null;
    if (target) {
        void router.push(target);
        return;
    }

    const state = successState.value;
    const entity = schema.value?.entity ?? '';
    if (!state || state.kind !== 'submitted' || !state.recordId || entity === '' || actionBusy.value !== '') return;

    actionBusy.value = action.code;
    try {
        const result = await executeEntityAction(entity, state.recordId, action.code, { version: state.version });
        const rawVersion = result.record?.version;
        const version = typeof rawVersion === 'number' ? rawVersion : state.version;
        successState.value = {
            ...state,
            message: result.message || t('Executed: {0}', [action.label]),
            version,
            allowedActions: result.allowedActions,
        };
        toast.success(result.message || t('{0} succeeded', [action.label]));
    } catch (error) {
        toast.error(errorMessage(error));
    } finally {
        actionBusy.value = '';
    }
}

watch(
    () => [route.params.code, route.query.record_id, route.query.scan_value, route.query.scan_field],
    () => {
        if (route.name === 'form') {
            void load();
        }
    },
);

function handleQueueFlushed(event: Event): void {
    const detail = (event as CustomEvent<{ item?: { id?: string } }>).detail;
    const state = successState.value;
    if (!state || state.kind !== 'queued' || !state.queueItemId) return;
    if (!detail?.item || detail.item.id !== state.queueItemId) return;

    // AppShell auto-flushed this queued submission; reflect the success state.
    successState.value = {
        kind: 'submitted',
        message: t('Offline form submitted'),
        recordId: state.recordId,
        version: state.version,
        allowedActions: [],
        redirect: null,
        queueItemId: null,
    };
    toast.success(t('Submitted'));
}

onMounted(() => {
    window.addEventListener('pagehide', flushDraft);
    window.addEventListener('h5:queue-flushed', handleQueueFlushed);
    document.addEventListener('visibilitychange', handleVisibilityChange);
    void load();
});

onBeforeUnmount(() => {
    flushDraft();
    window.removeEventListener('pagehide', flushDraft);
    window.removeEventListener('h5:queue-flushed', handleQueueFlushed);
    document.removeEventListener('visibilitychange', handleVisibilityChange);
    ready = false;
    if (saveTimer !== null) {
        window.clearTimeout(saveTimer);
        saveTimer = null;
    }
});
</script>

<template>
    <div>
        <StateBlock :loading="loading" :error="loadError" :loading-text="t('Loading form…')" @retry="load">
            <template v-if="schema && !successState">
                <div class="row-between" style="margin: 0 2px 10px; align-items: flex-start">
                    <div>
                        <h2 class="page-title" style="margin: 0">{{ schema.name || schema.code }}</h2>
                        <div class="meta-row" style="margin-top: 4px">
                            <span class="chip" :class="schema.recordId ? 'chip-primary' : 'chip-success'">
                                {{ schema.recordId ? t('Edit #{0}', [schema.recordId]) : t('New') }}
                            </span>
                            <span v-if="schema.version !== null" class="chip">{{ t('Version v') }}{{ schema.version }}</span>
                            <span v-if="draftSavedAt" class="muted small">{{ t('Draft saved') }} {{ clock(draftSavedAt) }}</span>
                        </div>
                    </div>
                </div>

                <div v-if="scanNotice" class="banner" :class="scanNotice.type === 'success' ? 'banner-success' : 'banner-warning'" role="status">
                    <span>{{ scanNotice.text }}</span>
                    <button type="button" class="link-btn" @click="scanNotice = null">{{ t('Got it') }}</button>
                </div>

                <div v-if="draftRestoredAt" class="banner banner-info" role="status">
                    <span>{{ t('Local draft restored (saved at ') }} {{ formatDateTime(new Date(draftRestoredAt).toISOString(), timezone) }})</span>
                    <button type="button" class="link-btn" @click="discardDraft">{{ t('Clear Draft') }}</button>
                </div>

                <div v-if="generalError" class="banner banner-danger" role="alert">{{ generalError }}</div>

                <FormRenderer
                    ref="renderer"
                    :schema="schema"
                    :model-value="values"
                    :errors="errors"
                    :submitting="submitting"
                    :active-action="submittingAction"
                    :business-type="businessType"
                    @update:model-value="onFieldChange"
                    @submit="handleSubmit"
                    @blur-field="onBlurField"
                    @update:uploading="uploading = $event"
                    @error="toast.error($event)"
                />
            </template>

            <template v-else-if="schema && successState">
                <div class="card" style="text-align: center; padding: 26px 16px">
                    <div
                        aria-hidden="true"
                        style="width: 54px; height: 54px; border-radius: 50%; margin: 0 auto 12px; display: flex; align-items: center; justify-content: center; font-size: 26px; color: #fff"
                        :style="{ background: successState.kind === 'submitted' ? 'var(--h5-success)' : 'var(--h5-warning)' }"
                    >
                        {{ successState.kind === 'submitted' ? '✓' : '⏳' }}
                    </div>
                    <h2 style="font-size: 18px; font-weight: 700; margin-bottom: 6px">
                        {{ successState.kind === 'submitted' ? t('Submitted') : t('Saved to offline queue') }}
                    </h2>
                    <p class="muted" style="font-size: 14px">{{ successState.message }}</p>
                    <p v-if="successState.recordId" class="muted small" style="margin-top: 6px">{{ t('Record ID: #') }}{{ successState.recordId }}</p>

                    <div v-if="successState.kind === 'queued'" class="btn-row" style="margin-top: 16px">
                        <button type="button" class="btn btn-primary" :disabled="retrying || !networkState.online" @click="retryQueued">
                            {{ retrying ? t('Retrying…') : t('Retry Submission Now') }}
                        </button>
                        <RouterLink to="/scan" class="btn btn-secondary">{{ t('View Offline Queue') }}</RouterLink>
                    </div>

                    <div v-if="successState.kind === 'submitted' && successState.allowedActions.length > 0" class="btn-row" style="margin-top: 16px">
                        <button
                            v-for="action in successState.allowedActions"
                            :key="action.code"
                            type="button"
                            class="btn btn-secondary"
                            :disabled="actionBusy !== ''"
                            @click="openAllowedAction(action)"
                        >
                            {{ actionBusy === action.code ? t('Processing…') : action.label }}
                        </button>
                    </div>

                    <div class="btn-row" style="margin-top: 12px">
                        <button
                            v-if="schema.recordId === null"
                            type="button"
                            class="btn btn-secondary"
                            @click="resetForm"
                        >
                            {{ successState.kind === 'queued' ? t('Fill Another New Form') : t('Fill Another') }}
                        </button>
                        <button type="button" class="btn btn-primary" @click="goTodos">{{ t('Return to Todos') }}</button>
                    </div>
                </div>
            </template>
        </StateBlock>
    </div>
</template>
