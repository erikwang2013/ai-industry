<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import StateBlock from '../components/StateBlock.vue';
import { auth } from '../lib/auth';
import {
    CARD_TYPE_LABELS,
    canPerform,
    classifyCardType,
    getApprovalDetail,
    normalizeAttachment,
    performApprovalAction,
    type ApprovalActionCode,
    type ApprovalDetail,
} from '../lib/business';
import { downloadAttachment } from '../lib/download';
import { ApiError, newId } from '../lib/http';
import { networkState } from '../lib/offline';
import { toast } from '../lib/toast';
import { TIMEOUT_LABELS, errorMessage, formatBytes, formatDateTime } from '../lib/util';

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

const ACTION_META: Record<ApprovalActionCode, { label: string; title: string; confirm: string; danger?: boolean }> = {
    approve: { label: '通过', title: '通过审批', confirm: '确认通过' },
    reject: { label: '驳回', title: '驳回申请', confirm: '确认驳回', danger: true },
    transfer: { label: '转交', title: '转交审批', confirm: '确认转交' },
    withdraw: { label: '撤回', title: '撤回申请', confirm: '确认撤回' },
};

const actions = computed<ApprovalActionCode[]>(() => {
    if (!detail.value) return [];
    return (['approve', 'reject', 'transfer', 'withdraw'] as ApprovalActionCode[]).filter((action) => canPerform(detail.value as ApprovalDetail, action));
});

const cardTypeLabel = computed(() => (detail.value ? CARD_TYPE_LABELS[classifyCardType(detail.value.subject.raw)] : ''));
const timeoutState = computed(() => {
    const raw = detail.value?.subject.raw.timeout_state;
    return typeof raw === 'string' ? raw : '';
});
const infoEntries = computed(() => Object.entries(detail.value?.info ?? {}));

function formatAny(value: unknown): string {
    if (value === null || value === undefined || value === '') return '—';
    if (typeof value === 'boolean') return value ? '是' : '否';
    if (Array.isArray(value)) {
        if (value.length === 0) return '—';
        return value.map((item) => formatAny(item)).join('、');
    }
    if (typeof value === 'object') return JSON.stringify(value);
    return String(value);
}

async function load(): Promise<void> {
    if (businessId.value === 0 || businessType.value === '') {
        loading.value = false;
        error.value = '无效的业务单据编号';
        return;
    }
    loading.value = true;
    error.value = '';
    try {
        detail.value = await getApprovalDetail(businessType.value, businessId.value);
    } catch (err) {
        if (!networkState.online) error.value = '当前处于离线状态，审批详情需要联网获取，请联网后重试';
        else if (err instanceof ApiError && err.code === 'APPROVAL_NOT_FOUND') error.value = '未找到该审批事项，可能已被撤回或删除';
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
        sheetError.value = '请填写驳回原因';
        return;
    }
    let transferTo: number | undefined;
    if (action === 'transfer') {
        const parsed = Number(sheetTransferTo.value);
        if (!Number.isInteger(parsed) || parsed <= 0) {
            sheetError.value = '请输入有效的转交对象用户编号';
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
        toast.success(result.message || `${ACTION_META[action].label}成功`);
        actionSheet.value = null;
        void nextTick(restoreFocus);
        await load();
    } catch (err) {
        if (isTransient(err)) {
            sheetError.value = '网络异常，操作结果尚未确认。可点击“重试”安全重试（复用同一幂等键，不会重复处理）。';
            return;
        }
        if (err instanceof ApiError) {
            if (err.code === 'SELF_APPROVAL_FORBIDDEN') {
                sheetError.value = '不能审批自己提交的申请';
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
        <StateBlock :loading="loading" :error="error" loading-text="正在加载审批详情…" @retry="load">
            <template v-if="detail">
                <!-- summary -->
                <div class="card">
                    <div class="row row-wrap" style="margin-bottom: 8px">
                        <span class="chip chip-primary">{{ cardTypeLabel }}</span>
                        <span class="chip" :class="`status-${detail.subject.approvalStatus}`">{{ detail.subject.statusLabel }}</span>
                        <span v-if="timeoutState && timeoutState !== 'ok'" class="chip chip-danger">
                            {{ TIMEOUT_LABELS[timeoutState] ?? timeoutState }}
                        </span>
                        <span v-if="detail.subject.version !== null" class="chip">版本 v{{ detail.subject.version }}</span>
                    </div>
                    <h2 style="font-size: 18px; font-weight: 700; margin-bottom: 8px; word-break: break-word">{{ detail.subject.title }}</h2>
                    <dl class="kv-list">
                        <dt>业务类型</dt>
                        <dd>{{ detail.subject.businessType }} #{{ detail.subject.businessId }}</dd>
                        <dt>提交人</dt>
                        <dd>{{ detail.subject.submitterName || (detail.subject.submitterId ?? '—') }}</dd>
                        <dt>当前处理人</dt>
                        <dd>{{ detail.subject.approverName || (detail.subject.approverId ?? '—') }}</dd>
                        <dt>提交时间</dt>
                        <dd>{{ formatDateTime(detail.subject.submittedAt, timezone) }}</dd>
                        <template v-if="detail.subject.decidedAt">
                            <dt>处理时间</dt>
                            <dd>{{ formatDateTime(detail.subject.decidedAt, timezone) }}</dd>
                        </template>
                    </dl>
                </div>

                <!-- AI summary -->
                <div v-if="detail.aiSummary || detail.aiImpact" class="card">
                    <div class="section-title" style="margin-top: 0">
                        <span>AI 摘要与影响分析</span>
                    </div>
                    <p v-if="detail.aiSummary" style="font-size: 14px; white-space: pre-wrap; margin-bottom: 8px">{{ detail.aiSummary }}</p>
                    <div v-if="detail.aiImpact" class="banner banner-info" style="margin-bottom: 0">
                        <span>{{ detail.aiImpact }}</span>
                    </div>
                </div>

                <!-- business info -->
                <div v-if="infoEntries.length > 0" class="card">
                    <div class="section-title" style="margin-top: 0"><span>业务信息</span></div>
                    <dl class="kv-list">
                        <template v-for="[key, value] in infoEntries" :key="key">
                            <dt>{{ key }}</dt>
                            <dd>{{ formatAny(value) }}</dd>
                        </template>
                    </dl>
                </div>

                <!-- diff -->
                <div v-if="detail.diff.length > 0" class="card">
                    <div class="section-title" style="margin-top: 0"><span>变更前后对比</span></div>
                    <div v-for="row in detail.diff" :key="row.field" class="diff-row">
                        <strong style="font-size: 13px">{{ row.label }}</strong>
                        <div class="diff-before"><span class="muted small">变更前：</span>{{ formatAny(row.before) }}</div>
                        <div class="diff-after"><span class="muted small">变更后：</span>{{ formatAny(row.after) }}</div>
                    </div>
                </div>

                <!-- attachments -->
                <div v-if="detail.attachments.length > 0" class="card">
                    <div class="section-title" style="margin-top: 0"><span>附件</span></div>
                    <div class="attach-list" style="margin-top: 0">
                        <div v-for="att in detail.attachments" :key="att.id" class="attach-item">
                            <span class="name">
                                {{ att.filename }}
                                <span v-if="att.size !== null" class="muted small">（{{ formatBytes(att.size) }}）</span>
                            </span>
                            <button type="button" class="link-btn" :disabled="downloadingId === att.id" @click="download(att.raw)">
                                {{ downloadingId === att.id ? '下载中…' : '下载' }}
                            </button>
                        </div>
                    </div>
                </div>

                <!-- history -->
                <div class="card">
                    <div class="section-title" style="margin-top: 0"><span>审批记录</span></div>
                    <div v-if="detail.history.length === 0" class="muted small">暂无审批记录</div>
                    <div v-for="item in detail.history" :key="item.id" class="timeline-item">
                        <div class="head">
                            <span>{{ item.actionLabel }}</span>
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
                <p v-else class="muted small" style="text-align: center; margin: 12px 0 4px">当前状态无可执行操作</p>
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
            >
                <div class="row-between" style="margin-bottom: 10px">
                    <h2 style="margin: 0">{{ ACTION_META[actionSheet].title }}</h2>
                    <button type="button" class="header-btn" aria-label="关闭" :disabled="submitting" @click="closeSheet">×</button>
                </div>

                <p v-if="actionSheet === 'reject'" class="banner banner-warning">驳回后申请将退回提交人，请填写明确的驳回原因。</p>
                <p v-if="actionSheet === 'withdraw'" class="banner banner-warning">撤回后该申请将终止审批流程。</p>
                <p v-if="sheetError" class="banner banner-danger" role="alert">{{ sheetError }}</p>

                <div v-if="actionSheet === 'transfer'" class="form-group">
                    <label class="form-label" for="transfer-user">
                        转交对象用户编号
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
                        placeholder="请输入接收人的用户 ID"
                    />
                </div>

                <div class="form-group" style="margin-bottom: 0">
                    <label class="form-label" for="action-comment">
                        {{ actionSheet === 'reject' ? '驳回原因' : actionSheet === 'approve' ? '审批意见（可选）' : actionSheet === 'transfer' ? '转交说明（可选）' : '撤回原因（可选）' }}
                        <span v-if="actionSheet === 'reject'" class="required" aria-hidden="true">*</span>
                    </label>
                    <textarea
                        id="action-comment"
                        v-model="sheetComment"
                        class="textarea"
                        rows="3"
                        :placeholder="actionSheet === 'reject' ? '请填写驳回原因' : '可填写补充说明'"
                        :disabled="submitting"
                    ></textarea>
                </div>

                <div class="sheet-actions">
                    <button type="button" class="btn btn-secondary" :disabled="submitting" @click="closeSheet">取消</button>
                    <button
                        type="button"
                        class="btn"
                        :class="ACTION_META[actionSheet].danger ? 'btn-danger' : 'btn-primary'"
                        :disabled="submitting"
                        @click="submitAction"
                    >
                        <span v-if="submitting" class="spinner spinner-sm" aria-hidden="true"></span>
                        {{ submitting ? '提交中…' : ACTION_META[actionSheet].confirm }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
