<script setup lang="ts">
import { t } from '../lib/i18n';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import StateBlock from '../components/StateBlock.vue';
import { trapTabKey } from '../lib/a11y';
import { auth } from '../lib/auth';
import {
    canPerform,
    cardTypeLabel as cardTypeLabelOf,
    classifyCardType,
    getApprovalDetail,
    historyActionLabel,
    normalizeAttachment,
    performApprovalAction,
    type ApprovalActionCode,
    type ApprovalDetail,
} from '../lib/business';
import { downloadAttachment } from '../lib/download';
import { ApiError, newId } from '../lib/http';
import { networkState } from '../lib/offline';
import { toast } from '../lib/toast';
import { errorMessage, formatBytes, formatDateTime, statusLabel, timeoutLabel } from '../lib/util';

const route = useRoute();
const timezone = auth.timezone;

const businessType = computed(() => String(route.params.businessType ?? ''));
const businessId = computed(() => {
    const value = Number(route.params.businessId);
    return Number.isInteger(value) && value > 0 ? value : 0;
});

const detail = ref<ApprovalDetail | null>(null);
const loading = ref(true);
const error = ref('');
const downloadingId = ref<number | null>(null);

const actionSheet = ref<ApprovalActionCode | null>(null);
const sheetComment = ref('');
const sheetTransferTo = ref('');
const sheetError = ref('');
const submitting = ref(false);
const sheetEl = ref<HTMLElement | null>(null);
let sheetKey = '';
let lastFocused: HTMLElement | null = null;

function restoreFocus(): void {
    const target = lastFocused;
    lastFocused = null;
    if (target && target.isConnected && typeof target.focus === 'function') {
        target.focus();
    }
}

const ACTION_META = computed<Record<ApprovalActionCode, { label: string; title: string; confirm: string; danger?: boolean }>>(() => ({
    approve: { label: t('Approve'), title: t('Approve Request'), confirm: t('Confirm Approve') },
    reject: { label: t('Reject'), title: t('Reject Request'), confirm: t('Confirm Reject'), danger: true },
    transfer: { label: t('Transfer'), title: t('Transfer Approval'), confirm: t('Confirm Transfer') },
    withdraw: { label: t('Withdraw'), title: t('Withdraw Request'), confirm: t('Confirm Withdrawal') },
}));

const actions = computed<ApprovalActionCode[]>(() => {
    if (!detail.value) return [];
    return (['approve', 'reject', 'transfer', 'withdraw'] as ApprovalActionCode[]).filter((action) => canPerform(detail.value as ApprovalDetail, action));
});

const cardTypeLabel = computed(() => (detail.value ? cardTypeLabelOf(classifyCardType(detail.value.subject.raw)) : ''));
const timeoutState = computed(() => {
    const raw = detail.value?.subject.raw.timeout_state;
    return typeof raw === 'string' ? raw : '';
});
const infoEntries = computed(() => Object.entries(detail.value?.info ?? {}));

function formatAny(value: unknown): string {
    if (value === null || value === undefined || value === '') return '—';
    if (typeof value === 'boolean') return value ? t('Yes') : t('No');
    if (Array.isArray(value)) {
        if (value.length === 0) return '—';
        return value.map((item) => formatAny(item)).join(', ');
    }
    if (typeof value === 'object') return JSON.stringify(value);
    return String(value);
}

async function load(): Promise<void> {
    if (businessId.value === 0 || businessType.value === '') {
        loading.value = false;
        error.value = t('Invalid business record ID');
        return;
    }
    loading.value = true;
    error.value = '';
    try {
        detail.value = await getApprovalDetail(businessType.value, businessId.value);
    } catch (err) {
        if (!networkState.online) error.value = t('Offline; approval details require a network connection. Reconnect and retry.');
        else if (err instanceof ApiError && err.code === 'APPROVAL_NOT_FOUND') error.value = t('Approval item not found; it may have been withdrawn or deleted');
        else error.value = errorMessage(err);
    } finally {
        loading.value = false;
    }
}

function openAction(action: ApprovalActionCode): void {
    lastFocused = typeof document !== 'undefined' ? (document.activeElement as HTMLElement | null) : null;
    actionSheet.value = action;
    sheetComment.value = '';
    sheetTransferTo.value = '';
    sheetError.value = '';
    sheetKey = newId('idem');
    void nextTick(() => sheetEl.value?.focus());
}

function closeSheet(): void {
    if (submitting.value) return;
    actionSheet.value = null;
    void nextTick(restoreFocus);
}

function isTransient(err: unknown): boolean {
    return err instanceof ApiError && (err.status === 0 || err.status === 408 || err.status === 425 || err.status === 429 || err.status >= 500);
}

async function submitAction(): Promise<void> {
    const action = actionSheet.value;
    if (!action || submitting.value || !detail.value) return;
    sheetError.value = '';

    if (action === 'reject' && sheetComment.value.trim() === '') {
        sheetError.value = t('Please enter a rejection reason');
        return;
    }
    let transferTo: number | undefined;
    if (action === 'transfer') {
        const parsed = Number(sheetTransferTo.value);
        if (!Number.isInteger(parsed) || parsed <= 0) {
            sheetError.value = t('Please enter a valid transfer recipient user ID');
            return;
        }
        transferTo = parsed;
    }

    submitting.value = true;
    try {
        const result = await performApprovalAction(
            businessType.value,
            businessId.value,
            action,
            {
                comment: sheetComment.value,
                transferToUserId: transferTo,
                version: detail.value.subject.version,
            },
            sheetKey,
        );
        toast.success(result.message || t('{0} succeeded', [ACTION_META.value[action].label]));
        actionSheet.value = null;
        void nextTick(restoreFocus);
        await load();
    } catch (err) {
        if (isTransient(err)) {
            sheetError.value = t('Network error; operation result unconfirmed. Tap Retry to safely retry (reuses the same idempotency key; no duplicate processing).');
            return;
        }
        if (err instanceof ApiError) {
            if (err.code === 'SELF_APPROVAL_FORBIDDEN') {
                sheetError.value = t('Cannot approve a request you submitted');
            } else if (['INVALID_TRANSITION', 'APPROVAL_NOT_PENDING', 'APPROVAL_NOT_FOUND', 'CONFLICT'].includes(err.code) || err.status === 409) {
                toast.error(errorMessage(err));
                actionSheet.value = null;
                void nextTick(restoreFocus);
                await load();
                return;
            } else {
                sheetError.value = errorMessage(err);
            }
        } else {
            sheetError.value = errorMessage(err);
        }
        // Non-transient failure: next attempt is a fresh request.
        sheetKey = newId('idem');
    } finally {
        submitting.value = false;
    }
}

async function download(att: unknown): Promise<void> {
    const info = normalizeAttachment(att);
    if (!info) return;
    if (downloadingId.value !== null) return;
    downloadingId.value = info.id;
    try {
        await downloadAttachment(info.id, info.filename);
    } catch (err) {
        toast.error(errorMessage(err));
    } finally {
        downloadingId.value = null;
    }
}

watch(
    () => [route.params.businessType, route.params.businessId],
    () => {
        void load();
    },
);

onMounted(() => {
    void load();
});
</script>

<template>
    <div>
        <StateBlock :loading="loading" :error="error" :loading-text="t('Loading approval details…')" @retry="load">
            <template v-if="detail">
                <!-- summary -->
                <div class="card">
                    <div class="row row-wrap" style="margin-bottom: 8px">
                        <span class="chip chip-primary">{{ cardTypeLabel }}</span>
                        <span class="chip" :class="`status-${detail.subject.approvalStatus}`">{{ statusLabel(detail.subject.approvalStatus) }}</span>
                        <span v-if="timeoutState && timeoutState !== 'ok'" class="chip chip-danger">
                            {{ timeoutLabel(timeoutState) }}
                        </span>
                        <span v-if="detail.subject.version !== null" class="chip">{{ t('Version v') }}{{ detail.subject.version }}</span>
                    </div>
                    <h2 style="font-size: 18px; font-weight: 700; margin-bottom: 8px; word-break: break-word">{{ detail.subject.title }}</h2>
                    <dl class="kv-list">
                        <dt>{{ t('Business Type') }}</dt>
                        <dd>{{ detail.subject.businessType }} #{{ detail.subject.businessId }}</dd>
                        <dt>{{ t('Submitter') }}</dt>
                        <dd>{{ detail.subject.submitterName || (detail.subject.submitterId ?? '—') }}</dd>
                        <dt>{{ t('Current Assignee') }}</dt>
                        <dd>{{ detail.subject.approverName || (detail.subject.approverId ?? '—') }}</dd>
                        <dt>{{ t('Submitted At') }}</dt>
                        <dd>{{ formatDateTime(detail.subject.submittedAt, timezone) }}</dd>
                        <template v-if="detail.subject.decidedAt">
                            <dt>{{ t('Processed At') }}</dt>
                            <dd>{{ formatDateTime(detail.subject.decidedAt, timezone) }}</dd>
                        </template>
                    </dl>
                </div>

                <!-- AI summary -->
                <div v-if="detail.aiSummary || detail.aiImpact" class="card">
                    <div class="section-title" style="margin-top: 0">
                        <span>{{ t('AI Summary & Impact Analysis') }}</span>
                    </div>
                    <p v-if="detail.aiSummary" style="font-size: 14px; white-space: pre-wrap; margin-bottom: 8px">{{ detail.aiSummary }}</p>
                    <div v-if="detail.aiImpact" class="banner banner-info" style="margin-bottom: 0">
                        <span>{{ detail.aiImpact }}</span>
                    </div>
                </div>

                <!-- business info -->
                <div v-if="infoEntries.length > 0" class="card">
                    <div class="section-title" style="margin-top: 0"><span>{{ t('Business Info') }}</span></div>
                    <dl class="kv-list">
                        <template v-for="[key, value] in infoEntries" :key="key">
                            <dt>{{ key }}</dt>
                            <dd>{{ formatAny(value) }}</dd>
                        </template>
                    </dl>
                </div>

                <!-- diff -->
                <div v-if="detail.diff.length > 0" class="card">
                    <div class="section-title" style="margin-top: 0"><span>{{ t('Before / After Comparison') }}</span></div>
                    <div v-for="row in detail.diff" :key="row.field" class="diff-row">
                        <strong style="font-size: 13px">{{ row.label }}</strong>
                        <div class="diff-before"><span class="muted small">{{ t('Before: ') }}</span>{{ formatAny(row.before) }}</div>
                        <div class="diff-after"><span class="muted small">{{ t('After: ') }}</span>{{ formatAny(row.after) }}</div>
                    </div>
                </div>

                <!-- attachments -->
                <div v-if="detail.attachments.length > 0" class="card">
                    <div class="section-title" style="margin-top: 0"><span>{{ t('Attachments') }}</span></div>
                    <div class="attach-list" style="margin-top: 0">
                        <div v-for="att in detail.attachments" :key="att.id" class="attach-item">
                            <span class="name">
                                {{ att.filename }}
                                <span v-if="att.size !== null" class="muted small">({{ formatBytes(att.size) }})</span>
                            </span>
                            <button type="button" class="link-btn" :disabled="downloadingId === att.id" @click="download(att.raw)">
                                {{ downloadingId === att.id ? t('Downloading…') : t('Download') }}
                            </button>
                        </div>
                    </div>
                </div>

                <!-- history -->
                <div class="card">
                    <div class="section-title" style="margin-top: 0"><span>{{ t('Approval History') }}</span></div>
                    <div v-if="detail.history.length === 0" class="muted small">{{ t('No approval history') }}</div>
                    <div v-for="item in detail.history" :key="item.id" class="timeline-item">
                        <div class="head">
                            <span>{{ historyActionLabel(item) }}</span>
                            <span v-if="item.actorName" class="muted small">{{ item.actorName }}</span>
                            <span v-if="item.nodeName" class="chip">{{ item.nodeName }}</span>
                            <span class="muted small" style="margin-left: auto">{{ formatDateTime(item.createdAt, timezone) }}</span>
                        </div>
                        <p v-if="item.comment" class="comment">{{ item.comment }}</p>
                    </div>
                </div>

                <!-- actions -->
                <div v-if="actions.length > 0" class="sticky-actions">
                    <button
                        v-for="action in actions"
                        :key="action"
                        type="button"
                        class="btn"
                        :class="{
                            'btn-primary': action === 'approve',
                            'btn-danger-outline': action === 'reject',
                            'btn-secondary': action === 'transfer' || action === 'withdraw',
                        }"
                        @click="openAction(action)"
                    >
                        {{ ACTION_META[action].label }}
                    </button>
                </div>
                <p v-else class="muted small" style="text-align: center; margin: 12px 0 4px">{{ t('No actions available in the current state') }}</p>
            </template>
        </StateBlock>

        <!-- action sheet -->
        <div v-if="actionSheet" class="sheet-backdrop" @click.self="closeSheet">
            <div
                ref="sheetEl"
                class="sheet"
                role="dialog"
                aria-modal="true"
                :aria-label="ACTION_META[actionSheet].title"
                tabindex="-1"
                @keydown.esc="closeSheet"
                @keydown.tab="trapTabKey($event, sheetEl)"
            >
                <div class="row-between" style="margin-bottom: 10px">
                    <h2 style="margin: 0">{{ ACTION_META[actionSheet].title }}</h2>
                    <button type="button" class="header-btn" :aria-label="t('Close')" :disabled="submitting" @click="closeSheet">×</button>
                </div>

                <p v-if="actionSheet === 'reject'" class="banner banner-warning">{{ t('Rejecting returns the request to the submitter; please provide a clear rejection reason.') }}</p>
                <p v-if="actionSheet === 'withdraw'" class="banner banner-warning">{{ t('Withdrawing will terminate the approval workflow.') }}</p>
                <p v-if="sheetError" class="banner banner-danger" role="alert">{{ sheetError }}</p>

                <div v-if="actionSheet === 'transfer'" class="form-group">
                    <label class="form-label" for="transfer-user">
                        {{ t('Transfer Recipient User ID') }}
                        <span class="required" aria-hidden="true">*</span>
                    </label>
                    <input
                        id="transfer-user"
                        v-model="sheetTransferTo"
                        class="input"
                        type="number"
                        inputmode="numeric"
                        min="1"
                        step="1"
                        :placeholder="t('Please enter the recipient user ID')"
                    />
                </div>

                <div class="form-group" style="margin-bottom: 0">
                    <label class="form-label" for="action-comment">
                        {{ actionSheet === 'reject' ? t('Rejection Reason') : actionSheet === 'approve' ? t('Approval comment (optional)') : actionSheet === 'transfer' ? t('Transfer note (optional)') : t('Withdrawal reason (optional)') }}
                        <span v-if="actionSheet === 'reject'" class="required" aria-hidden="true">*</span>
                    </label>
                    <textarea
                        id="action-comment"
                        v-model="sheetComment"
                        class="textarea"
                        rows="3"
                        :placeholder="actionSheet === 'reject' ? t('Please enter a rejection reason') : t('Optional explanation')"
                        :disabled="submitting"
                    ></textarea>
                </div>

                <div class="sheet-actions">
                    <button type="button" class="btn btn-secondary" :disabled="submitting" @click="closeSheet">{{ t('Cancel') }}</button>
                    <button
                        type="button"
                        class="btn"
                        :class="ACTION_META[actionSheet].danger ? 'btn-danger' : 'btn-primary'"
                        :disabled="submitting"
                        @click="submitAction"
                    >
                        <span v-if="submitting" class="spinner spinner-sm" aria-hidden="true"></span>
                        {{ submitting ? t('Submitting…') : ACTION_META[actionSheet].confirm }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
