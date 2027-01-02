import { t } from './i18n';
/**
 * Business API adapter for Design-03 endpoints (meta/forms/attachments/approvals).
 *
 * The backend controllers for these endpoints live on sibling branches; every
 * function here isolates URL, request body and response normalization so the
 * UI never depends on a single response shape. Replace this file (or the
 * endpoint map) when the backend contract lands.
 */
import { api } from './client';
import { ApiError, newId, normalizeFieldErrors } from './http';
import { buildSubmitValues, normalizeFormSchema, type FormSchema } from './form';
import { getRuntimeConfig } from './runtime';
import { APPROVAL_STATUS_LABELS, localizedLabels, safeExternalUrl, statusLabel, timeoutLabel } from './util';

export const endpoints = {
    manifest: '/meta/manifest',
    formSchema: (code: string) => `/meta/forms/${encodeURIComponent(code)}`,
    dictionaries: (dict: string) => `/meta/dictionaries/${encodeURIComponent(dict)}`,
    lookup: (entity: string) => `/lookup/${encodeURIComponent(entity)}`,
    submit: (code: string) => `/forms/${encodeURIComponent(code)}/submit`,
    attachments: '/attachments',
    attachmentPresign: '/attachments/presign',
    attachmentComplete: '/attachments/complete',
    attachmentDelete: (id: number) => `/attachments/${id}`,
    attachmentDownload: (id: number) => `/attachments/${id}/download`,
    approvalsInbox: '/approvals/inbox',
    approvalsOutbox: '/approvals/outbox',
    approvalDetail: (type: string, id: number) => `/approvals/${encodeURIComponent(type)}/${id}`,
    approvalAction: (type: string, id: number, action: string) => `/approvals/${encodeURIComponent(type)}/${id}/${encodeURIComponent(action)}`,
    notifications: '/notifications',
    notificationRead: (id: number) => `/notifications/${id}/read`,
    notificationsReadAll: '/notifications/read-all',
    notificationPreferences: '/me/notification-preferences',
};

function isRecord(value: unknown): value is Record<string, unknown> {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function str(value: unknown, fallback = ''): string {
    if (typeof value === 'string') return value;
    if (typeof value === 'number') return String(value);
    return fallback;
}

function num(value: unknown, fallback = 0): number {
    const parsed = typeof value === 'number' ? value : Number(value);
    return Number.isFinite(parsed) ? parsed : fallback;
}

function numOrNull(value: unknown): number | null {
    if (value === null || value === undefined || value === '') return null;
    const parsed = Number(value);
    return Number.isFinite(parsed) ? parsed : null;
}

function pick(record: Record<string, unknown>, ...keys: string[]): unknown {
    for (const key of keys) {
        const value = record[key];
        if (value !== undefined && value !== null) return value;
    }
    return undefined;
}

/* --------------------------------- paging --------------------------------- */

export interface PageResult<T> {
    items: T[];
    total: number;
    page: number;
    perPage: number;
    lastPage: number;
    hasMore: boolean;
}

export function normalizePage<T>(
    raw: unknown,
    mapItem: (item: unknown) => T,
    fallbackPage = 1,
    fallbackPerPage = 20,
): PageResult<T> {
    const page = Math.max(1, Math.trunc(fallbackPage));
    const perPage = Math.max(1, Math.trunc(fallbackPerPage));

    if (Array.isArray(raw)) {
        const all = raw.map(mapItem);
        const start = (page - 1) * perPage;
        return {
            items: all.slice(start, start + perPage),
            total: all.length,
            page,
            perPage,
            lastPage: Math.max(1, Math.ceil(all.length / perPage)),
            hasMore: start + perPage < all.length,
        };
    }

    const obj = isRecord(raw) ? raw : {};
    const listRaw = Array.isArray(obj.items)
        ? obj.items
        : Array.isArray(obj.data)
            ? obj.data
            : Array.isArray(obj.list)
                ? obj.list
                : Array.isArray(obj.records)
                    ? obj.records
                    : [];
    const items = listRaw.map(mapItem);
    const hasTotal = obj.total !== undefined && obj.total !== null;
    const total = hasTotal ? num(obj.total, items.length) : items.length;
    const currentPage = num(pick(obj, 'page', 'current_page'), page);
    const pageSize = Math.max(1, num(pick(obj, 'per_page', 'page_size', 'perPage'), perPage) || items.length || perPage);
    const computedLast = Math.max(1, Math.ceil(total / pageSize));
    const explicitLast = numOrNull(pick(obj, 'last_page', 'lastPage'));
    const nextUrl = pick(obj, 'next_page_url', 'nextPageUrl');
    const hasMore = hasTotal
        ? currentPage < (explicitLast ?? computedLast)
        : typeof obj.has_more === 'boolean'
            ? obj.has_more
            : Boolean(nextUrl);
    const lastPage = explicitLast ?? (hasTotal ? computedLast : hasMore ? currentPage + 1 : Math.max(1, currentPage));

    return {
        items,
        total,
        page: currentPage,
        perPage: pageSize,
        lastPage: Math.max(lastPage, currentPage),
        hasMore,
    };
}

/* --------------------------------- manifest -------------------------------- */

export interface ManifestForm {
    code: string;
    name: string;
    entity: string;
    description: string;
    quick: boolean;
}

export interface QuickEntry {
    code: string;
    label: string;
    entity: string;
}

export interface Manifest {
    forms: ManifestForm[];
    quickEntries: QuickEntry[];
}

export function normalizeManifest(raw: unknown): Manifest {
    const obj = isRecord(raw) ? raw : {};
    const root = isRecord(obj.manifest) ? obj.manifest : obj;
    const formsRaw = root.forms ?? root.entities ?? [];
    const forms: ManifestForm[] = [];

    const entries = Array.isArray(formsRaw)
        ? formsRaw.map((item, index) => [String(index), item] as const)
        : isRecord(formsRaw)
            ? Object.entries(formsRaw)
            : [];
    for (const [key, item] of entries) {
        if (typeof item === 'string') {
            forms.push({ code: item, name: item, entity: '', description: '', quick: false });
            continue;
        }
        if (!isRecord(item)) continue;
        const code = str(pick(item, 'code', 'form_code', 'key', 'slug'), key);
        if (code === '') continue;
        forms.push({
            code,
            name: str(pick(item, 'name', 'title', 'label'), code),
            entity: str(pick(item, 'entity', 'entity_key', 'entity_code'), ''),
            description: str(pick(item, 'description', 'desc'), ''),
            quick: Boolean(item.quick ?? item.is_quick ?? item.shortcut ?? false),
        });
    }

    const quickRaw = root.quick_entries ?? root.quickEntries ?? root.shortcuts ?? root.entries;
    const quickEntries: QuickEntry[] = [];
    if (Array.isArray(quickRaw)) {
        for (const item of quickRaw) {
            if (typeof item === 'string') {
                const form = forms.find((f) => f.code === item);
                quickEntries.push({ code: item, label: form?.name ?? item, entity: form?.entity ?? '' });
            } else if (isRecord(item)) {
                const code = str(pick(item, 'form_code', 'code', 'form', 'action'), '');
                if (code === '') continue;
                const form = forms.find((f) => f.code === code);
                quickEntries.push({
                    code,
                    label: str(pick(item, 'label', 'name', 'title'), form?.name ?? code),
                    entity: str(pick(item, 'entity', 'entity_key'), form?.entity ?? ''),
                });
            }
        }
    }
    if (quickEntries.length === 0) {
        const flagged = forms.filter((f) => f.quick);
        for (const form of flagged.length > 0 ? flagged : forms.slice(0, 8)) {
            quickEntries.push({ code: form.code, label: form.name, entity: form.entity });
        }
    }

    return { forms, quickEntries };
}

export async function getManifest(): Promise<Manifest> {
    return normalizeManifest(await api.get<unknown>(endpoints.manifest));
}

/* ------------------------------- dictionaries ------------------------------ */

export interface LookupOption {
    id: number;
    label: string;
    sublabel?: string;
    raw: Record<string, unknown>;
}

export function normalizeOptions(raw: unknown): { code: string; label: string }[] {
    const obj = isRecord(raw) ? raw : {};
    const listRaw = Array.isArray(raw)
        ? raw
        : Array.isArray(obj.items)
            ? obj.items
            : Array.isArray(obj.data)
                ? obj.data
                : isRecord(obj.items)
                    ? Object.entries(obj.items).map(([code, label]) => ({ code, label }))
                    : isRecord(obj.data)
                        ? Object.entries(obj.data).map(([code, label]) => ({ code, label }))
                        : [];
    const options: { code: string; label: string }[] = [];
    for (const item of listRaw) {
        if (typeof item === 'string' || typeof item === 'number') {
            options.push({ code: String(item), label: String(item) });
        } else if (isRecord(item)) {
            const code = str(pick(item, 'code', 'value', 'key', 'id'), '');
            if (code === '') continue;
            options.push({ code, label: str(pick(item, 'label', 'name', 'text', 'title'), code) });
        }
    }
    return options;
}

const dictionaryCache = new Map<string, { code: string; label: string }[]>();

export function clearDictionaryCache(): void {
    dictionaryCache.clear();
}

export async function getDictionary(code: string): Promise<{ code: string; label: string }[]> {
    const key = code.trim();
    if (key === '') return [];
    const cached = dictionaryCache.get(key);
    if (cached) return cached;
    const raw = await api.get<unknown>(endpoints.dictionaries(key));
    const options = normalizeOptions(raw);
    dictionaryCache.set(key, options);
    return options;
}

/* ---------------------------------- lookup --------------------------------- */

export function normalizeLookup(raw: unknown): LookupOption[] {
    const obj = isRecord(raw) ? raw : {};
    const listRaw = Array.isArray(raw)
        ? raw
        : Array.isArray(obj.items)
            ? obj.items
            : Array.isArray(obj.data)
                ? obj.data
                : Array.isArray(obj.options)
                    ? obj.options
                    : Array.isArray(obj.results)
                        ? obj.results
                        : [];
    const options: LookupOption[] = [];
    for (const item of listRaw) {
        if (!isRecord(item)) continue;
        const id = numOrNull(pick(item, 'id', 'value', 'record_id'));
        if (id === null || id <= 0) continue;
        const label = str(
            pick(item, 'label', 'name', 'title', 'display_name', 'username', 'code', 'no'),
            `#${id}`,
        );
        const sub = pick(item, 'sublabel', 'subtitle', 'description', 'mobile', 'spec', 'code');
        options.push({
            id,
            label,
            sublabel: sub !== undefined && str(sub) !== '' && str(sub) !== label ? str(sub) : undefined,
            raw: item,
        });
    }
    return options;
}

export async function lookupEntity(entity: string, keyword: string, page = 1, perPage = 20): Promise<PageResult<LookupOption>> {
    const path = endpoints.lookup(entity);
    const query = { keyword: keyword.trim(), page, per_page: perPage };
    let raw: unknown;
    try {
        raw = await api.get<unknown>(path, { query });
    } catch (error) {
        // Some design endpoints use POST for lookups; fall back on 404/405 only.
        if (error instanceof ApiError && (error.status === 404 || error.status === 405)) {
            raw = await api.post<unknown>(path, query);
        } else {
            throw error;
        }
    }
    return normalizePage(raw, (item) => normalizeLookup([item])[0], page, perPage);
}

export async function lookupOne(entity: string, id: number): Promise<LookupOption | null> {
    const page = await lookupEntity(entity, String(id), 1, 5);
    return page.items.find((item) => item.id === id) ?? null;
}

/* ----------------------------------- forms --------------------------------- */

export async function getFormSchema(code: string, recordId?: number | null): Promise<FormSchema> {
    const raw = await api.get<unknown>(endpoints.formSchema(code), {
        query: recordId && recordId > 0 ? { id: recordId } : undefined,
    });
    return normalizeFormSchema(raw, code);
}

export interface SubmitResult {
    recordId: number | null;
    record: Record<string, unknown> | null;
    allowedActions: { code: string; label: string; url?: string }[];
    redirect: string | null;
    message: string | null;
    raw: unknown;
}

function normalizeAllowedActions(raw: unknown): { code: string; label: string; url?: string }[] {
    if (!Array.isArray(raw)) return [];
    const actions: { code: string; label: string; url?: string }[] = [];
    for (const item of raw) {
        if (typeof item === 'string') {
            actions.push({ code: item, label: actionLabel(item) });
        } else if (isRecord(item)) {
            const code = str(pick(item, 'code', 'action', 'key'), '');
            if (code === '') continue;
            const url = str(item.url ?? item.href ?? '', '');
            actions.push({ code, label: str(pick(item, 'label', 'name', 'title'), actionLabel(code)), ...(url ? { url } : {}) });
        }
    }
    return actions;
}

export function normalizeSubmitResult(raw: unknown): SubmitResult {
    const obj = isRecord(raw) ? raw : {};
    const result = isRecord(obj.result) ? obj.result : obj;
    const record = isRecord(result.record)
        ? result.record
        : isRecord(obj.record)
            ? obj.record
            : isRecord(result.data) && !Array.isArray(result.data)
                ? result.data
                : isRecord(obj.data) && !Array.isArray(obj.data)
                    ? obj.data
                    : null;
    const recordId = numOrNull(
        pick(result, 'record_id', 'recordId', 'id')
        ?? pick(obj, 'record_id', 'recordId')
        ?? (record ? pick(record, 'id', 'record_id') : undefined),
    );
    const redirect = str(
        pick(result, 'redirect', 'redirect_url', 'redirect_to')
        ?? pick(obj, 'redirect', 'redirect_url', 'redirect_to')
        ?? (record ? pick(record, 'redirect', 'redirect_url') : undefined),
        '',
    ) || null;
    const allowed = result.allowed_actions ?? result.available_actions ?? obj.allowed_actions ?? result.next_actions ?? obj.next_actions;

    return {
        recordId: recordId && recordId > 0 ? recordId : null,
        record,
        allowedActions: normalizeAllowedActions(allowed),
        redirect,
        message: str(obj.message ?? result.message ?? '', '') || null,
        raw,
    };
}

export interface SubmitOptions {
    action?: string;
    recordId?: number | null;
    version?: number | null;
    idempotencyKey?: string;
}

export function buildSubmitBody(
    schema: FormSchema,
    values: Record<string, unknown>,
    options: SubmitOptions & { idempotencyKey?: string } = {},
): Record<string, unknown> {
    const data = buildSubmitValues(schema, values);
    const action = options.action || 'submit';
    const meta: Record<string, unknown> = { action };
    if (options.version !== null && options.version !== undefined) meta.version = options.version;
    if (options.recordId) meta.record_id = options.recordId;

    if (getRuntimeConfig().submitStyle === 'wrapped') {
        return { data, ...meta };
    }
    return { ...data, ...meta };
}

/** Submit a pre-built payload; used by the offline queue so retries reuse the exact body + key. */
export async function submitPayload(
    code: string,
    body: Record<string, unknown>,
    idempotencyKey: string,
): Promise<SubmitResult & { idempotencyKey: string }> {
    const raw = await api.post<unknown>(endpoints.submit(code), body, { idempotencyKey });
    return { ...normalizeSubmitResult(raw), idempotencyKey };
}

/** Submit one form action. Caller passes a stable idempotencyKey to make retries safe. */
export async function submitForm(
    code: string,
    schema: FormSchema,
    values: Record<string, unknown>,
    options: SubmitOptions = {},
): Promise<SubmitResult & { idempotencyKey: string }> {
    const idempotencyKey = options.idempotencyKey || newId('idem');
    const body = buildSubmitBody(schema, values, {
        action: options.action || 'submit',
        recordId: options.recordId ?? schema.recordId,
        version: options.version ?? schema.version,
    });
    return submitPayload(code, body, idempotencyKey);
}

/* -------------------------------- attachments ------------------------------ */

export interface AttachmentInfo {
    id: number;
    filename: string;
    size: number | null;
    mime: string | null;
    url: string | null;
    raw: Record<string, unknown>;
}

export function normalizeAttachment(raw: unknown): AttachmentInfo | null {
    if (!isRecord(raw)) return null;
    const nested = isRecord(raw.attachment) ? { ...raw, ...raw.attachment } : raw;
    const id = numOrNull(pick(nested, 'id', 'attachment_id', 'file_id'));
    if (id === null || id <= 0) return null;
    return {
        id,
        filename: str(pick(nested, 'filename', 'original_name', 'name', 'file_name'), t('Attachment #{0}', [id])),
        size: numOrNull(pick(nested, 'size', 'size_bytes', 'file_size')),
        mime: str(pick(nested, 'mime', 'mime_type', 'content_type'), '') || null,
        url: safeExternalUrl(pick(nested, 'url', 'download_url', 'preview_url')),
        raw: nested,
    };
}

export interface AttachmentUploadMeta {
    businessType: string;
    businessId: number;
    fieldCode?: string;
    sensitivityLevel?: string;
}

export function buildAttachmentFormData(file: File | Blob, filename: string, meta: AttachmentUploadMeta): FormData {
    const form = new FormData();
    form.append('file', file, filename);
    form.append('business_type', meta.businessType);
    form.append('business_id', String(meta.businessId));
    if (meta.fieldCode) form.append('field_code', meta.fieldCode);
    if (meta.sensitivityLevel) form.append('sensitivity_level', meta.sensitivityLevel);
    return form;
}

async function uploadDirect(
    file: File,
    meta: AttachmentUploadMeta,
    onProgress?: (percent: number) => void,
): Promise<AttachmentInfo> {
    const form = buildAttachmentFormData(file, file.name, meta);
    const raw = await api.upload<unknown>(endpoints.attachments, form, { onProgress });
    const attachment = normalizeAttachment(raw);
    if (!attachment) {
        throw new ApiError('UPLOAD_INVALID_RESPONSE', t('Upload response is missing the attachment ID'), 500);
    }
    return attachment;
}

function isSafeUploadUrl(raw: string): boolean {
    if (raw.includes('\\')) return false;
    try {
        const url = new URL(raw, window.location.origin);
        if (url.protocol === 'https:') return true;
        return url.protocol === 'http:' && url.origin === window.location.origin;
    } catch {
        return false;
    }
}

function isSameOriginUrl(raw: string): boolean {
    if (raw.includes('\\')) return false;
    try {
        return new URL(raw, window.location.origin).origin === window.location.origin;
    } catch {
        return false;
    }
}

async function sha256Hex(file: Blob): Promise<string | null> {
    try {
        if (typeof crypto === 'undefined' || !crypto.subtle) return null;
        const buffer = await crypto.subtle.digest('SHA-256', await file.arrayBuffer());
        return Array.from(new Uint8Array(buffer)).map((b) => b.toString(16).padStart(2, '0')).join('');
    } catch {
        return null;
    }
}

/**
 * Presign flow for attachments created before a concrete business id exists
 * (new record forms): presign -> PUT to storage -> complete.
 */
async function uploadViaPresign(
    file: File,
    meta: AttachmentUploadMeta,
    onProgress?: (percent: number) => void,
): Promise<AttachmentInfo> {
    const token = api.getTokenSafe();
    const presign = await api.post<Record<string, unknown>>(endpoints.attachmentPresign, {
        filename: file.name,
        mime: file.type || 'application/octet-stream',
        size: file.size,
        business_type: meta.businessType,
        business_id: meta.businessId,
        ...(meta.fieldCode ? { field_code: meta.fieldCode } : {}),
        ...(meta.sensitivityLevel ? { sensitivity_level: meta.sensitivityLevel } : {}),
    });
    if (presign.direct_upload === true) {
        return uploadDirect(file, meta, onProgress);
    }

    const uploadUrl = str(presign.upload_url ?? presign.url, '');
    const attachmentToken = str(presign.attachment_token ?? presign.token, '');
    if (uploadUrl === '' || attachmentToken === '' || !isSafeUploadUrl(uploadUrl)) {
        throw new ApiError('UPLOAD_INVALID_RESPONSE', t('Invalid presigned upload URL'), 500);
    }

    const headers: Record<string, string> = { 'Content-Type': file.type || 'application/octet-stream' };
    if (isRecord(presign.headers)) {
        for (const [key, value] of Object.entries(presign.headers)) {
            if (typeof value === 'string' && key.toLowerCase() !== 'authorization' && key.toLowerCase() !== 'host') {
                headers[key] = value;
            }
        }
    }
    const sameOrigin = isSameOriginUrl(uploadUrl);
    if (sameOrigin && token) headers.Authorization = `Bearer ${token}`;

    const sha256 = await sha256Hex(file);
    if (!sha256) {
        throw new ApiError('UPLOAD_HASH_UNAVAILABLE', t('Unable to compute the file checksum; using direct upload'), 0, {}, undefined, true);
    }

    onProgress?.(0);
    let response: Response;
    try {
        response = await fetch(uploadUrl, { method: 'PUT', headers, body: file });
    } catch {
        throw new ApiError('NETWORK_ERROR', t('File upload failed; check your network'), 0, {}, undefined, true);
    }
    if (!response.ok) {
        throw new ApiError('UPLOAD_FAILED', t('File upload failed (HTTP {0})', [response.status]), response.status, {}, undefined, response.status >= 500 || response.status === 429);
    }
    onProgress?.(90);

    const raw = await api.post<unknown>(endpoints.attachmentComplete, {
        token: attachmentToken,
        sha256,
        size_bytes: file.size,
    });
    onProgress?.(100);
    const attachment = normalizeAttachment(raw);
    if (!attachment) throw new ApiError('UPLOAD_INVALID_RESPONSE', t('Upload response is missing the attachment ID'), 500);
    return attachment;
}

export async function uploadAttachment(
    file: File,
    meta: AttachmentUploadMeta,
    onProgress?: (percent: number) => void,
): Promise<AttachmentInfo> {
    if (!meta.businessType) throw new ApiError('VALIDATION_FAILED', t('Business type is missing; cannot upload attachments'), 422);
    const canHash = typeof crypto !== 'undefined' && !!crypto.subtle && typeof crypto.subtle.digest === 'function';
    if (meta.businessId > 0 || !canHash) {
        return uploadDirect(file, meta, onProgress);
    }
    try {
        return await uploadViaPresign(file, meta, onProgress);
    } catch (error) {
        // Backend without presign routes yet (or hash unavailable): fall through to direct multipart.
        if (error instanceof ApiError && (error.status === 404 || error.status === 405 || error.code === 'UPLOAD_HASH_UNAVAILABLE')) {
            return uploadDirect(file, meta, onProgress);
        }
        throw error;
    }
}

export async function deleteAttachment(id: number): Promise<void> {
    await api.delete(endpoints.attachmentDelete(id), { body: { confirm: true } });
}

/** Execute a state-machine/business action on an existing entity record. */
export async function executeEntityAction(
    entity: string,
    id: number,
    action: string,
    options: { version?: number | null; idempotencyKey?: string } = {},
): Promise<SubmitResult & { idempotencyKey: string }> {
    const key = options.idempotencyKey || newId('idem');
    const body: Record<string, unknown> = {};
    if (options.version !== null && options.version !== undefined) body.version = options.version;
    const raw = await api.post<unknown>(
        `/entities/${encodeURIComponent(entity)}/${id}/actions/${encodeURIComponent(action)}`,
        body,
        { idempotencyKey: key },
    );
    return { ...normalizeSubmitResult(raw), idempotencyKey: key };
}

/* -------------------------------- approvals -------------------------------- */

export type CardType = 'approval' | 'task' | 'confirmation';

const CARD_TYPE_KEYS: Record<CardType, string> = {
    approval: 'Approval Card',
    task: 'Task Card',
    confirmation: 'Confirmation Card',
};

export const CARD_TYPE_LABELS: Record<CardType, string> = localizedLabels(CARD_TYPE_KEYS) as Record<CardType, string>;

export function cardTypeLabel(type: string): string {
    return type in CARD_TYPE_KEYS ? t(CARD_TYPE_KEYS[type as CardType]) : type;
}

export function classifyCardType(raw: Record<string, unknown>): CardType {
    const explicit = str(pick(raw, 'card_type', 'cardType', 'kind', 'card_kind'), '').toLowerCase();
    if (['task', 'todo', t('Tasks'), t('Task Card')].includes(explicit)) return 'task';
    if (['confirmation', 'confirm', t('Confirm'), t('Confirmation Card')].includes(explicit)) return 'confirmation';
    if (['approval', 'approve', t('Approval'), t('Approval Card')].includes(explicit)) return 'approval';
    const businessType = str(pick(raw, 'business_type', 'businessType'), '').toLowerCase();
    if (businessType.includes('confirm') || businessType.includes('ack')) return 'confirmation';
    if (businessType.includes('task') || businessType.includes('todo')) return 'task';
    return 'approval';
}

export interface ApprovalCardItem {
    id: string;
    businessType: string;
    businessId: number;
    title: string;
    summary: string;
    status: string;
    statusLabel: string;
    timeoutState: string;
    timeoutLabel: string;
    cardType: CardType;
    cardLabel: string;
    submitterName: string;
    nodeName: string;
    submittedAt: string;
    version: number | null;
    source: 'inbox' | 'submitted' | 'processed';
    raw: Record<string, unknown>;
}

const ACTION_KEYS: Record<string, string> = {
    submit: 'Submit Request',
    create: 'Create',
    update: 'Update',
    approve: 'Approve',
    reject: 'Reject',
    transfer: 'Transfer',
    withdraw: 'Withdraw',
    cancel: 'Cancel',
    remind: 'Reminder',
    escalate: 'Upgrade',
    auto_approve: 'Auto-approved',
    expire: 'Overdue',
    revive: 'Reactivate',
};

export function actionLabel(action: string): string {
    return ACTION_KEYS[action] ? t(ACTION_KEYS[action]) : action;
}

export function historyActionLabel(item: HistoryItem): string {
    const mapped = actionLabel(item.action);
    return mapped !== item.action ? mapped : (item.actionLabel || item.action);
}

export function normalizeApprovalItem(
    raw: unknown,
    source: ApprovalCardItem['source'] = 'inbox',
): ApprovalCardItem {
    const obj = isRecord(raw) ? raw : {};
    const subject = isRecord(obj.subject) ? obj.subject : {};
    const merged = { ...subject, ...obj };
    const businessType = str(pick(merged, 'business_type', 'businessType', 'object_type', 'entity'), 'unknown');
    const businessId = num(pick(merged, 'business_id', 'businessId', 'object_id', 'record_id', 'id'), 0);
    let status = str(pick(merged, 'approval_status', 'status', 'state'), '');
    if (status === '' && source === 'processed') {
        const acted = str(pick(merged, 'action', 'action_code'), '').toLowerCase();
        status = acted === 'approve' ? 'approved'
            : acted === 'reject' ? 'rejected'
                : acted === 'transfer' ? 'transferred'
                    : acted === 'withdraw' ? 'withdrawn'
                        : 'processed';
    }
    if (status === '') status = 'pending';
    const timeoutState = str(pick(merged, 'timeout_state', 'timeoutState'), 'ok');
    const cardType = classifyCardType(merged);
    const submitter = isRecord(merged.submitter) ? merged.submitter : {};
    const title = str(
        pick(merged, 'title', 'subject_title', 'summary_title', 'business_title'),
        str(pick(subject, 'title'), ''),
    );
    const summary = str(
        pick(merged, 'summary', 'description', 'subject_summary', 'business_summary'),
        '',
    );

    return {
        id: `${businessType}:${businessId}`,
        businessType,
        businessId,
        title: title || (businessId > 0 ? `${businessType} #${businessId}` : t('Business Record')),
        summary: isRecord(summary) || Array.isArray(summary) ? '' : summary,
        status,
        statusLabel: APPROVAL_STATUS_LABELS[status] ?? str(merged.status_label, status),
        timeoutState,
        timeoutLabel: timeoutLabel(timeoutState),
        cardType,
        cardLabel: cardTypeLabel(cardType),
        submitterName: str(pick(merged, 'submitter_name', 'applicant_name', 'creator_name'), str(pick(submitter, 'name', 'username'), '')),
        nodeName: str(pick(merged, 'node_name', 'current_node_name', 'step_name', 'current_step'), ''),
        submittedAt: str(pick(merged, 'submitted_at', 'created_at', 'applied_at'), ''),
        version: numOrNull(pick(merged, 'version')),
        source,
        raw: merged,
    };
}

export function filterInboxItems(items: ApprovalCardItem[], cardType: CardType | 'all'): ApprovalCardItem[] {
    if (cardType === 'all') return items;
    return items.filter((item) => item.cardType === cardType);
}

export interface ListParams {
    page?: number;
    perPage?: number;
    businessType?: string;
    status?: string;
    cardType?: CardType | 'all';
}

export async function listInbox(params: ListParams = {}): Promise<PageResult<ApprovalCardItem>> {
    const page = params.page ?? 1;
    const perPage = params.perPage ?? 20;
    const query: Record<string, string | number | undefined> = { page, per_page: perPage };
    if (params.businessType) query.business_type = params.businessType;
    if (params.status) query.status = params.status;
    const raw = await api.get<unknown>(endpoints.approvalsInbox, { query });
    const pageResult = normalizePage(raw, (item) => normalizeApprovalItem(item, 'inbox'), page, perPage);
    if (params.cardType && params.cardType !== 'all') {
        pageResult.items = filterInboxItems(pageResult.items, params.cardType);
    }
    return pageResult;
}

export interface OutboxResult {
    submitted: PageResult<ApprovalCardItem>;
    processed: PageResult<ApprovalCardItem>;
}

export async function listOutbox(params: ListParams = {}): Promise<OutboxResult> {
    const page = params.page ?? 1;
    const perPage = params.perPage ?? 20;
    const query: Record<string, string | number | undefined> = { page, per_page: perPage };
    if (params.businessType) query.business_type = params.businessType;
    const raw = await api.get<unknown>(endpoints.approvalsOutbox, { query });
    const obj = isRecord(raw) ? raw : {};

    const map = (item: unknown, source: ApprovalCardItem['source']) => normalizeApprovalItem(item, source);
    const hasSplit = 'processed' in obj || 'submitted' in obj;
    const submittedRaw = hasSplit ? (obj.submitted ?? obj.items) : Array.isArray(raw) ? raw : obj;
    const processedRaw = hasSplit ? obj.processed : [];

    const submitted = normalizePage(submittedRaw, (item) => map(item, 'submitted'), page, perPage);
    const processed = normalizePage(processedRaw, (item) => map(item, 'processed'), page, perPage);
    if (params.cardType && params.cardType !== 'all') {
        submitted.items = filterInboxItems(submitted.items, params.cardType);
        processed.items = filterInboxItems(processed.items, params.cardType);
    }
    return { submitted, processed };
}

export interface ApprovalSubject {
    businessType: string;
    businessId: number;
    title: string;
    approvalStatus: string;
    statusLabel: string;
    submitterId: number | null;
    submitterName: string;
    approverId: number | null;
    approverName: string;
    submittedAt: string;
    decidedAt: string;
    version: number | null;
    raw: Record<string, unknown>;
}

export interface DiffRow {
    field: string;
    label: string;
    before: unknown;
    after: unknown;
}

export interface HistoryItem {
    id: string;
    action: string;
    actionLabel: string;
    actorName: string;
    comment: string;
    createdAt: string;
    nodeName: string;
    raw: Record<string, unknown>;
}

export interface ApprovalDetail {
    subject: ApprovalSubject;
    history: HistoryItem[];
    availableActions: string[];
    availableActionsProvided: boolean;
    allowTransfer: boolean;
    allowWithdraw: boolean;
    diff: DiffRow[];
    info: Record<string, unknown>;
    attachments: AttachmentInfo[];
    aiSummary: string | null;
    aiImpact: string | null;
    raw: Record<string, unknown>;
}

const META_KEYS = new Set([
    'id', 'tenant_id', 'business_type', 'business_id', 'submitter_id', 'approver_id',
    'approval_status', 'status', 'state', 'version', 'submitted_at', 'decided_at',
    'created_at', 'updated_at', 'deleted_at', 'title', 'summary', 'before', 'after',
    'history', 'available_actions', 'allow_transfer', 'allow_withdraw', 'attachments',
    'ai_summary', 'ai_impact', 'changed_fields', 'diff', 'changes', 'subject',
]);

function normalizeDiff(raw: Record<string, unknown>, subject: Record<string, unknown>): DiffRow[] {
    const rows: DiffRow[] = [];
    const labelOf = (field: string, explicit?: unknown) => str(explicit, field);

    const fromPairs = (before: unknown, after: unknown) => {
        if (!isRecord(before) && !isRecord(after)) return;
        const beforeObj = isRecord(before) ? before : {};
        const afterObj = isRecord(after) ? after : {};
        for (const key of new Set([...Object.keys(beforeObj), ...Object.keys(afterObj)])) {
            if (key === 'version' || key === 'updated_at') continue;
            if (JSON.stringify(beforeObj[key]) !== JSON.stringify(afterObj[key])) {
                rows.push({ field: key, label: key, before: beforeObj[key] ?? null, after: afterObj[key] ?? null });
            }
        }
    };

    const beforeAfter = isRecord(raw.before_after) ? raw.before_after : null;
    fromPairs(
        raw.before ?? raw.before_data ?? raw.old_values ?? raw.old ?? beforeAfter?.before,
        raw.after ?? raw.after_data ?? raw.new_values ?? raw.new ?? beforeAfter?.after,
    );
    if (rows.length === 0) {
        fromPairs(subject.before ?? subject.before_data, subject.after ?? subject.after_data);
    }

    const changed = raw.changed_fields ?? raw.changes ?? raw.diff;
    if (rows.length === 0 && Array.isArray(changed)) {
        for (const entry of changed) {
            if (!isRecord(entry)) continue;
            const field = str(pick(entry, 'field', 'key', 'name'), '');
            if (field === '') continue;
            rows.push({
                field,
                label: labelOf(field, entry.label),
                before: entry.before ?? entry.old ?? entry.from ?? null,
                after: entry.after ?? entry.new ?? entry.to ?? null,
            });
        }
    } else if (rows.length === 0 && isRecord(changed)) {
        for (const [field, entry] of Object.entries(changed)) {
            if (isRecord(entry) && ('before' in entry || 'old' in entry || 'from' in entry || 'after' in entry || 'new' in entry || 'to' in entry)) {
                rows.push({
                    field,
                    label: labelOf(field, entry.label),
                    before: entry.before ?? entry.old ?? entry.from ?? null,
                    after: entry.after ?? entry.new ?? entry.to ?? null,
                });
            } else if (Array.isArray(entry) && entry.length === 2) {
                rows.push({ field, label: field, before: entry[0], after: entry[1] });
            }
        }
    }

    return rows;
}

function normalizeHistory(raw: unknown): HistoryItem[] {
    if (!Array.isArray(raw)) return [];
    const items: HistoryItem[] = [];
    for (const [index, entry] of raw.entries()) {
        if (!isRecord(entry)) continue;
        const action = str(pick(entry, 'action', 'action_code', 'event', 'type'), '');
        const actor = isRecord(entry.actor) ? entry.actor : isRecord(entry.operator) ? entry.operator : {};
        items.push({
            id: str(pick(entry, 'id', 'log_id'), String(index)),
            action,
            actionLabel: str(entry.action_label ?? entry.label, actionLabel(action) || action),
            actorName: str(pick(entry, 'actor_name', 'operator_name', 'user_name', 'approver_name', 'created_by_name'), str(pick(actor, 'name', 'username'), '')),
            comment: str(pick(entry, 'comment', 'remark', 'note', 'opinion'), ''),
            createdAt: str(pick(entry, 'created_at', 'acted_at', 'time', 'at'), ''),
            nodeName: str(pick(entry, 'node_name', 'step_name'), ''),
            raw: entry,
        });
    }
    return items;
}

function normalizeActionCodes(raw: unknown): string[] {
    if (!Array.isArray(raw)) return [];
    const codes: string[] = [];
    for (const item of raw) {
        if (typeof item === 'string') codes.push(item);
        else if (isRecord(item)) {
            const code = str(pick(item, 'code', 'action', 'key'), '');
            if (code) codes.push(code);
        }
    }
    return codes;
}

export function normalizeApprovalDetail(raw: unknown, fallbackType = '', fallbackId = 0): ApprovalDetail {
    const root = isRecord(raw) ? raw : {};
    const detail = isRecord(root.detail) ? { ...root, ...root.detail } : root;
    const subjectRaw = isRecord(detail.subject) ? { ...detail, ...detail.subject } : detail;

    const businessType = str(pick(subjectRaw, 'business_type', 'businessType'), fallbackType || 'unknown');
    const businessId = num(pick(subjectRaw, 'business_id', 'businessId', 'id'), fallbackId);
    const status = str(pick(subjectRaw, 'approval_status', 'status', 'state'), 'pending');
    const rawAvailable = detail.available_actions ?? detail.availableActions ?? detail.actions;
    const availableProvided = Array.isArray(rawAvailable);
    const available = normalizeActionCodes(rawAvailable);
    const allowTransfer = typeof detail.allow_transfer === 'boolean'
        ? detail.allow_transfer
        : available.includes('transfer');
    const allowWithdraw = typeof detail.allow_withdraw === 'boolean'
        ? detail.allow_withdraw
        : available.includes('withdraw');

    const subject: ApprovalSubject = {
        businessType,
        businessId,
        title: str(pick(subjectRaw, 'title', 'subject_title', 'business_title'), `${businessType} #${businessId}`),
        approvalStatus: status,
        statusLabel: APPROVAL_STATUS_LABELS[status] ?? statusLabel(status),
        submitterId: numOrNull(pick(subjectRaw, 'submitter_id', 'applicant_id')),
        submitterName: str(pick(subjectRaw, 'submitter_name', 'applicant_name', 'created_by_name'), ''),
        approverId: numOrNull(pick(subjectRaw, 'approver_id')),
        approverName: str(pick(subjectRaw, 'approver_name'), ''),
        submittedAt: str(pick(subjectRaw, 'submitted_at', 'created_at'), ''),
        decidedAt: str(pick(subjectRaw, 'decided_at', 'acted_at'), ''),
        version: numOrNull(pick(subjectRaw, 'version')),
        raw: subjectRaw,
    };

    const attachmentsRaw = detail.attachments ?? subject.raw.attachments ?? detail.files ?? [];
    const attachments = (Array.isArray(attachmentsRaw) ? attachmentsRaw : [])
        .map(normalizeAttachment)
        .filter((item): item is AttachmentInfo => item !== null);

    const infoSource = isRecord(detail.data)
        ? detail.data
        : isRecord(detail.record)
            ? detail.record
            : isRecord(detail.business)
                ? detail.business
                : isRecord(detail.business_summary)
                    ? detail.business_summary
                    : isRecord(detail.business_data)
                        ? detail.business_data
                        : null;
    const info: Record<string, unknown> = {};
    if (infoSource) {
        for (const [key, value] of Object.entries(infoSource)) {
            if (!META_KEYS.has(key) && key !== 'id' && key !== 'version') info[key] = value;
        }
    }

    const aiSummaryRaw = pick(detail, 'ai_summary', 'aiSummary') ?? (isRecord(detail.ai) ? pick(detail.ai, 'summary') : undefined);
    const aiImpactRaw = pick(detail, 'ai_impact', 'aiImpact') ?? (isRecord(detail.ai) ? pick(detail.ai, 'impact') : undefined);

    return {
        subject,
        history: normalizeHistory(detail.history ?? detail.records ?? detail.logs ?? detail.timeline ?? []),
        availableActions: available,
        availableActionsProvided: availableProvided,
        allowTransfer,
        allowWithdraw,
        diff: normalizeDiff(detail, subject.raw),
        info,
        attachments,
        aiSummary: str(aiSummaryRaw, '') || null,
        aiImpact: str(aiImpactRaw, '') || null,
        raw: detail,
    };
}

export async function getApprovalDetail(businessType: string, businessId: number): Promise<ApprovalDetail> {
    const raw = await api.get<unknown>(endpoints.approvalDetail(businessType, businessId));
    return normalizeApprovalDetail(raw, businessType, businessId);
}

export type ApprovalActionCode = 'approve' | 'reject' | 'transfer' | 'withdraw';

export interface ApprovalActionPayload {
    comment?: string;
    transferToUserId?: number;
    version?: number | null;
}

export function canPerform(detail: ApprovalDetail, action: ApprovalActionCode): boolean {
    if (detail.availableActionsProvided) {
        return detail.availableActions.includes(action);
    }
    if (detail.availableActions.length > 0) {
        return detail.availableActions.includes(action)
            || (action === 'transfer' && detail.allowTransfer)
            || (action === 'withdraw' && detail.allowWithdraw);
    }
    return detail.subject.approvalStatus === 'pending';
}

export function buildApprovalActionBody(action: ApprovalActionCode, payload: ApprovalActionPayload): Record<string, unknown> {
    const body: Record<string, unknown> = {};
    if (action === 'transfer') {
        body.transfer_to_user_id = payload.transferToUserId;
    }
    if (payload.comment && payload.comment.trim() !== '') body.comment = payload.comment.trim();
    if (payload.version !== null && payload.version !== undefined) body.version = payload.version;
    return body;
}

export async function performApprovalAction(
    businessType: string,
    businessId: number,
    action: ApprovalActionCode,
    payload: ApprovalActionPayload = {},
    idempotencyKey: string = newId('idem'),
): Promise<{ message: string | null; raw: unknown; idempotencyKey: string }> {
    const raw = await api.post<unknown>(
        endpoints.approvalAction(businessType, businessId, action),
        buildApprovalActionBody(action, payload),
        { idempotencyKey },
    );
    const obj = isRecord(raw) ? raw : {};
    return { message: str(obj.message ?? '', '') || null, raw, idempotencyKey };
}

/* ------------------------------ notifications ------------------------------ */

export interface NotificationItem {
    id: number;
    ruleId: number | null;
    templateCode: string;
    title: string;
    body: string;
    objectRef: string;
    objectType: string;
    objectId: number | null;
    url: string;
    status: string;
    readAt: string | null;
    deliveredAt: string | null;
    createdAt: string;
    isUnread: boolean;
    raw: Record<string, unknown>;
}

export function normalizeNotification(raw: unknown): NotificationItem {
    const obj = isRecord(raw) ? raw : {};
    const id = num(pick(obj, 'id', 'notification_id'), 0);
    const readAt = str(obj.read_at ?? '', '') || null;
    const status = str(obj.status, '');
    return {
        id,
        ruleId: numOrNull(obj.rule_id),
        templateCode: str(obj.template_code, ''),
        title: str(pick(obj, 'title', 'subject'), t('Notification')),
        body: str(obj.body ?? obj.content, ''),
        objectRef: str(pick(obj, 'object_ref', 'objectRef'), ''),
        objectType: str(obj.object_type, ''),
        objectId: numOrNull(obj.object_id),
        url: str(pick(obj, 'url', 'link'), ''),
        status,
        readAt,
        deliveredAt: str(obj.delivered_at ?? '', '') || null,
        createdAt: str(pick(obj, 'created_at', 'createdAt'), ''),
        isUnread: readAt === null && status !== 'read',
        raw: obj,
    };
}

export async function listNotifications(params: { page?: number; perPage?: number; unread?: boolean } = {}): Promise<PageResult<NotificationItem>> {
    const page = params.page ?? 1;
    const perPage = params.perPage ?? 20;
    const query: Record<string, string | number | undefined> = { page, per_page: perPage };
    if (params.unread) query.unread = 1;
    const raw = await api.get<unknown>(endpoints.notifications, { query });
    return normalizePage(raw, normalizeNotification, page, perPage);
}

export async function markNotificationRead(id: number): Promise<{ id: number; readAt: string | null }> {
    const raw = await api.post<unknown>(endpoints.notificationRead(id));
    const obj = isRecord(raw) ? raw : {};
    return { id: num(obj.id, id), readAt: str(obj.read_at, '') || new Date().toISOString() };
}

export async function markAllNotificationsRead(): Promise<{ updated: number }> {
    const raw = await api.post<unknown>(endpoints.notificationsReadAll);
    const obj = isRecord(raw) ? raw : {};
    return { updated: num(obj.updated ?? obj.count, 0) };
}

export async function fetchUnreadCount(): Promise<number> {
    const page = await listNotifications({ page: 1, perPage: 1, unread: true });
    return page.total;
}

/* -------------------------- notification preferences ----------------------- */

export interface NotificationPreference {
    rule_node: string;
    subscribed: boolean;
    locked: boolean;
    mandatory: boolean;
    mandatory_note: string;
    quiet_hours: { start: string; end: string } | null;
    preferred_channel: string;
    fallback_channel: string;
    label: string;
    raw: Record<string, unknown>;
}

export const NOTIFICATION_CHANNELS = ['inapp', 'wecom', 'wechat', 'smtp', 'sms'] as const;

export function normalizeQuietHours(raw: unknown): { start: string; end: string } | null {
    if (!isRecord(raw)) return null;
    const start = str(raw.start, '');
    const end = str(raw.end, '');
    if (!/^\d{2}:\d{2}$/.test(start) || !/^\d{2}:\d{2}$/.test(end) || start === end) return null;
    return { start, end };
}

export function normalizePreference(raw: unknown): NotificationPreference {
    const obj = isRecord(raw) ? raw : {};
    const mandatory = Boolean(obj.mandatory ?? obj.locked ?? false);
    const channel = (value: unknown, fallback: string) => {
        const text = str(value, '');
        return (NOTIFICATION_CHANNELS as readonly string[]).includes(text) ? text : fallback;
    };
    return {
        rule_node: str(pick(obj, 'rule_node', 'ruleNode', 'node', 'code'), ''),
        subscribed: Boolean(obj.subscribed ?? true),
        locked: Boolean(obj.locked ?? mandatory),
        mandatory,
        mandatory_note: str(pick(obj, 'mandatory_note', 'note', 'locked_note', 'description'), ''),
        quiet_hours: normalizeQuietHours(obj.quiet_hours ?? obj.quietHours),
        preferred_channel: channel(pick(obj, 'preferred_channel', 'preferredChannel'), 'inapp'),
        fallback_channel: channel(pick(obj, 'fallback_channel', 'fallbackChannel'), 'inapp'),
        label: str(pick(obj, 'label', 'name', 'title'), str(pick(obj, 'rule_node', 'ruleNode', 'node', 'code'), '')),
        raw: obj,
    };
}

export function normalizePreferencesResponse(raw: unknown): NotificationPreference[] {
    const obj = isRecord(raw) ? raw : {};
    const list = Array.isArray(raw)
        ? raw
        : Array.isArray(obj.preferences)
            ? obj.preferences
            : Array.isArray(obj.items)
                ? obj.items
                : [];
    return list.map(normalizePreference).filter((item) => item.rule_node !== '');
}

export async function getNotificationPreferences(): Promise<NotificationPreference[]> {
    const raw = await api.get<unknown>(endpoints.notificationPreferences);
    return normalizePreferencesResponse(raw);
}

export interface PreferenceUpdate {
    rule_node: string;
    subscribed: boolean;
    quiet_hours: { start: string; end: string } | null;
    preferred_channel: string;
    fallback_channel: string;
}

export function validateQuietHours(start: string, end: string, enabled: boolean): string | null {
    if (!enabled) return null;
    const pattern = /^([01]\d|2[0-3]):[0-5]\d$/;
    if (!pattern.test(start) || !pattern.test(end)) return t('Do Not Disturb time must be HH:MM');
    if (start === end) return t('Do Not Disturb start and end times cannot be the same');
    return null;
}

export async function updateNotificationPreferences(preferences: PreferenceUpdate[]): Promise<NotificationPreference[] | null> {
    const raw = await api.put<unknown>(endpoints.notificationPreferences, {
        preferences: preferences.map((item) => ({
            rule_node: item.rule_node,
            subscribed: item.subscribed,
            quiet_hours: item.quiet_hours,
            preferred_channel: item.preferred_channel,
            fallback_channel: item.fallback_channel,
        })),
    });
    const normalized = normalizePreferencesResponse(raw);
    return normalized.length > 0 ? normalized : null;
}

export function extractPreferenceErrors(error: unknown): Record<string, string[]> {
    if (error instanceof ApiError) {
        return normalizeFieldErrors(error.errors);
    }
    return {};
}
