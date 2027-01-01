import { t } from './i18n';
/**
 * Local persistence for form drafts and the offline submit queue.
 *
 * Keys are namespaced by tenant + user so drafts never leak across accounts.
 * Never store tokens or passwords here; tokens live in sessionStorage.
 */

export interface ScopeUser {
    id?: number | string | null;
    tenant_id?: number | string | null;
    tenant_code?: string | null;
}

export const DRAFT_PREFIX = 'draft:';
export const QUEUE_PREFIX = 'h5:queue:';
export const DRAFT_TTL_MS = 7 * 24 * 60 * 60 * 1000;
export const MAX_QUEUE_ITEMS = 50;

function sanitizePart(value: unknown): string {
    return String(value ?? '')
        .replace(/[^A-Za-z0-9_.-]/g, '_')
        .slice(0, 64) || '0';
}

export function userScope(user: ScopeUser | null | undefined): string {
    const tenant = sanitizePart(user?.tenant_id ?? user?.tenant_code ?? '0');
    const uid = sanitizePart(user?.id ?? 'anon');
    return `${tenant}:${uid}`;
}

function storage(): Storage | null {
    try {
        if (typeof window !== 'undefined' && window.localStorage) {
            return window.localStorage;
        }
    } catch {
        // Storage may be blocked (private mode / policy); degrade to memory-less drafts.
    }
    return null;
}

export interface DraftPayload {
    values: Record<string, unknown>;
    savedAt: number;
}

export interface StoredDraft extends DraftPayload {
    key: string;
    scope: string;
    formCode: string;
    formLabel: string;
    recordId: number | null;
}

export function draftKey(scope: string, formCode: string, recordId?: number | null): string {
    return `${DRAFT_PREFIX}${scope}:${sanitizePart(formCode)}:${recordId ?? 'new'}`;
}

export function saveDraft(
    scope: string,
    formCode: string,
    recordId: number | null | undefined,
    values: Record<string, unknown>,
): string {
    const key = draftKey(scope, formCode, recordId);
    const payload: DraftPayload = { values, savedAt: Date.now() };
    try {
        storage()?.setItem(key, JSON.stringify(payload));
    } catch {
        // Quota exceeded: keep the in-memory form state; next edit retries.
    }
    return key;
}

export function loadDraft(scope: string, formCode: string, recordId?: number | null): DraftPayload | null {
    const store = storage();
    if (!store) return null;
    const key = draftKey(scope, formCode, recordId);
    const raw = store.getItem(key);
    if (!raw) return null;
    try {
        const parsed = JSON.parse(raw) as Partial<DraftPayload>;
        if (!parsed || typeof parsed !== 'object' || typeof parsed.values !== 'object' || parsed.values === null) {
            store.removeItem(key);
            return null;
        }
        const savedAt = typeof parsed.savedAt === 'number' ? parsed.savedAt : 0;
        if (Date.now() - savedAt > DRAFT_TTL_MS) {
            store.removeItem(key);
            return null;
        }
        return { values: parsed.values as Record<string, unknown>, savedAt };
    } catch {
        store.removeItem(key);
        return null;
    }
}

export function clearDraft(scope: string, formCode: string, recordId?: number | null): void {
    try {
        storage()?.removeItem(draftKey(scope, formCode, recordId));
    } catch {
        // ignore
    }
}

export function listDrafts(scope: string, forms?: Record<string, string>): StoredDraft[] {
    const store = storage();
    if (!store) return [];
    const prefix = `${DRAFT_PREFIX}${scope}:`;
    const drafts: StoredDraft[] = [];

    for (let i = 0; i < store.length; i += 1) {
        const key = store.key(i);
        if (!key || !key.startsWith(prefix)) continue;
        const rest = key.slice(prefix.length);
        const lastColon = rest.lastIndexOf(':');
        if (lastColon <= 0) continue;
        const formCode = rest.slice(0, lastColon);
        const recordPart = rest.slice(lastColon + 1);
        const recordId = recordPart === 'new' ? null : Number(recordPart) || null;
        const raw = store.getItem(key);
        if (!raw) continue;
        try {
            const parsed = JSON.parse(raw) as Partial<DraftPayload>;
            if (!parsed || typeof parsed.values !== 'object' || parsed.values === null) continue;
            const savedAt = typeof parsed.savedAt === 'number' ? parsed.savedAt : 0;
            if (Date.now() - savedAt > DRAFT_TTL_MS) {
                store.removeItem(key);
                continue;
            }
            drafts.push({
                key,
                scope,
                formCode,
                formLabel: forms?.[formCode] ?? formCode,
                recordId,
                values: parsed.values as Record<string, unknown>,
                savedAt,
            });
        } catch {
            store.removeItem(key);
        }
    }

    return drafts.sort((a, b) => b.savedAt - a.savedAt);
}

export type QueueStatus = 'pending' | 'failed';

export interface QueuedSubmission {
    id: string;
    scope: string;
    formCode: string;
    values: Record<string, unknown>;
    action: string;
    recordId: number | null;
    version: number | null;
    idempotencyKey: string;
    createdAt: number;
    attempts: number;
    status: QueueStatus;
    lastError?: string;
    fieldErrors?: Record<string, string[]>;
}

export function queueStorageKey(scope: string): string {
    return `${QUEUE_PREFIX}${scope}`;
}

export function loadQueue(scope: string): QueuedSubmission[] {
    const store = storage();
    if (!store) return [];
    const raw = store.getItem(queueStorageKey(scope));
    if (!raw) return [];
    try {
        const parsed = JSON.parse(raw);
        if (!Array.isArray(parsed)) return [];
        return parsed.filter((item): item is QueuedSubmission => (
            item !== null
            && typeof item === 'object'
            && typeof item.id === 'string'
            && typeof item.formCode === 'string'
            && typeof item.idempotencyKey === 'string'
            && item.scope === scope
        ));
    } catch {
        return [];
    }
}

export function saveQueue(scope: string, items: QueuedSubmission[]): void {
    try {
        storage()?.setItem(queueStorageKey(scope), JSON.stringify(items.slice(0, MAX_QUEUE_ITEMS)));
    } catch {
        // ignore quota errors
    }
}

export function enqueueSubmission(item: QueuedSubmission): QueuedSubmission[] {
    const items = loadQueue(item.scope);
    if (items.length >= MAX_QUEUE_ITEMS) {
        throw new Error(t('Offline pending queue limit reached; go online and process existing items first'));
    }
    const next = [...items.filter((existing) => existing.id !== item.id && existing.idempotencyKey !== item.idempotencyKey), item];
    saveQueue(item.scope, next);
    return next;
}

export function updateQueueItem(scope: string, id: string, patch: Partial<QueuedSubmission>): QueuedSubmission[] {
    const next = loadQueue(scope).map((item) => (item.id === id ? { ...item, ...patch, scope } : item));
    saveQueue(scope, next);
    return next;
}

export function removeQueueItem(scope: string, id: string): QueuedSubmission[] {
    const next = loadQueue(scope).filter((item) => item.id !== id);
    saveQueue(scope, next);
    return next;
}

const SESSION_KEY = 'h5:session';

export interface StoredSession {
    token: string;
    expiresAt: string | null;
    user: unknown;
}

export function readSession(): StoredSession | null {
    try {
        if (typeof window === 'undefined' || !window.sessionStorage) return null;
        const raw = window.sessionStorage.getItem(SESSION_KEY);
        if (!raw) return null;
        const parsed = JSON.parse(raw) as Partial<StoredSession>;
        if (!parsed || typeof parsed.token !== 'string' || parsed.token === '') return null;
        if (typeof parsed.expiresAt === 'string' && parsed.expiresAt !== '') {
            const expires = new Date(parsed.expiresAt).getTime();
            if (!Number.isNaN(expires) && expires <= Date.now()) {
                window.sessionStorage.removeItem(SESSION_KEY);
                return null;
            }
        }
        return {
            token: parsed.token,
            expiresAt: typeof parsed.expiresAt === 'string' ? parsed.expiresAt : null,
            user: parsed.user ?? null,
        };
    } catch {
        return null;
    }
}

export function writeSession(session: StoredSession): void {
    try {
        window.sessionStorage.setItem(SESSION_KEY, JSON.stringify(session));
    } catch {
        // ignore
    }
}

export function clearStoredSession(): void {
    try {
        window.sessionStorage.removeItem(SESSION_KEY);
    } catch {
        // ignore
    }
}

function keysMatching(store: Storage, prefix: string): string[] {
    const keys: string[] = [];
    for (let i = 0; i < store.length; i += 1) {
        const key = store.key(i);
        if (key && key.startsWith(prefix)) keys.push(key);
    }
    return keys;
}

/** Remove drafts and queued submits belonging to one tenant/user scope. */
export function clearScope(scope: string): void {
    const store = storage();
    if (!store) return;
    for (const key of keysMatching(store, `${DRAFT_PREFIX}${scope}:`)) {
        store.removeItem(key);
    }
    store.removeItem(queueStorageKey(scope));
}

/** Remove local drafts/queue for all scopes except the given one (account switch). */
export function purgeOtherScopes(scope: string): void {
    const store = storage();
    if (!store) return;
    const keepDraftPrefix = `${DRAFT_PREFIX}${scope}:`;
    const keepQueueKey = queueStorageKey(scope);

    for (const key of keysMatching(store, DRAFT_PREFIX)) {
        if (!key.startsWith(keepDraftPrefix)) store.removeItem(key);
    }
    for (const key of keysMatching(store, QUEUE_PREFIX)) {
        if (key !== keepQueueKey) store.removeItem(key);
    }
}

/** Last known approvals/notifications caches are not persisted; nothing else to clear. */
export function clearAllLocalScopes(): void {
    const store = storage();
    if (!store) return;
    for (const key of keysMatching(store, DRAFT_PREFIX)) store.removeItem(key);
    for (const key of keysMatching(store, QUEUE_PREFIX)) store.removeItem(key);
}
