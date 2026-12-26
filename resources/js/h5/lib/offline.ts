import { reactive, ref } from 'vue';
import { ApiError, newId } from './http';
import { submitPayload, type SubmitResult } from './business';
import {
    clearDraft,
    enqueueSubmission,
    loadQueue,
    removeQueueItem,
    updateQueueItem,
    type QueuedSubmission,
} from './storage';
import { errorMessage, isOnline } from './util';

export const networkState = reactive({ online: isOnline() });

let networkBound = false;
export function bindNetworkListeners(): void {
    if (networkBound || typeof window === 'undefined') return;
    networkBound = true;
    window.addEventListener('online', () => {
        networkState.online = true;
    });
    window.addEventListener('offline', () => {
        networkState.online = false;
    });
}

export const queueRevision = ref(0);
export const flushState = reactive({ running: false, scope: '' });

function bumpQueue(): void {
    queueRevision.value += 1;
    if (typeof window !== 'undefined') {
        window.dispatchEvent(new CustomEvent('h5:queue-changed'));
    }
}

export function isTransientError(error: unknown): boolean {
    if (error instanceof ApiError) {
        return error.status === 0 || error.status === 408 || error.status === 425 || error.status === 429 || error.status >= 500;
    }
    return false;
}

export interface EnqueueInput {
    formCode: string;
    /** Already-built submit body (buildSubmitBody), replayed verbatim on flush. */
    payload: Record<string, unknown>;
    action: string;
    recordId: number | null;
    version: number | null;
    /** Reuse the in-flight request's key so a retry after a lost response stays idempotent. */
    idempotencyKey?: string;
}

export function enqueueOfflineSubmission(scope: string, input: EnqueueInput): QueuedSubmission {
    const item: QueuedSubmission = {
        id: newId('q'),
        scope,
        formCode: input.formCode,
        values: input.payload,
        action: input.action,
        recordId: input.recordId,
        version: input.version,
        idempotencyKey: input.idempotencyKey || newId('idem'),
        createdAt: Date.now(),
        attempts: 0,
        status: 'pending',
    };
    enqueueSubmission(item);
    bumpQueue();
    return item;
}

export interface FlushSummary {
    attempted: number;
    succeeded: number;
    failed: number;
    remaining: number;
    stopped: 'offline' | 'auth' | 'network' | null;
}

export async function flushQueue(
    scope: string,
    options: { ids?: string[]; includeFailed?: boolean } = {},
): Promise<FlushSummary> {
    const summary: FlushSummary = { attempted: 0, succeeded: 0, failed: 0, remaining: 0, stopped: null };
    if (scope === '' || flushState.running) {
        summary.remaining = scope ? loadQueue(scope).length : 0;
        return summary;
    }
    if (!networkState.online) {
        summary.stopped = 'offline';
        summary.remaining = loadQueue(scope).length;
        return summary;
    }

    flushState.running = true;
    flushState.scope = scope;
    try {
        const targets = options.ids ? new Set(options.ids) : null;
        const items = loadQueue(scope);
        for (const item of items) {
            if (targets && !targets.has(item.id)) continue;
            if (item.status === 'failed' && !options.includeFailed && !targets) continue;

            summary.attempted += 1;
            try {
                const result = await submitPayload(item.formCode, item.values, item.idempotencyKey);
                removeQueueItem(scope, item.id);
                clearDraft(scope, item.formCode, item.recordId);
                summary.succeeded += 1;
                bumpQueue();
                if (typeof window !== 'undefined') {
                    window.dispatchEvent(new CustomEvent('h5:queue-flushed', { detail: { item, result } }));
                }
            } catch (error) {
                const attempts = item.attempts + 1;
                if (error instanceof ApiError && error.status === 401) {
                    summary.stopped = 'auth';
                    break;
                }
                if (isTransientError(error)) {
                    updateQueueItem(scope, item.id, { attempts, lastError: errorMessage(error), status: 'pending' });
                    summary.stopped = 'network';
                    bumpQueue();
                    break;
                }
                const fieldErrors = error instanceof ApiError ? error.errors : {};
                updateQueueItem(scope, item.id, {
                    attempts,
                    status: 'failed',
                    lastError: errorMessage(error),
                    fieldErrors,
                });
                summary.failed += 1;
                bumpQueue();
            }
        }
        summary.remaining = loadQueue(scope).length;
        return summary;
    } finally {
        flushState.running = false;
        flushState.scope = '';
        bumpQueue();
    }
}

export async function retryQueuedItem(scope: string, id: string): Promise<FlushSummary> {
    return flushQueue(scope, { ids: [id], includeFailed: true });
}

export function removeQueuedItem(scope: string, id: string): void {
    removeQueueItem(scope, id);
    bumpQueue();
}

export function queueCounts(scope: string): { pending: number; failed: number; total: number } {
    const items = loadQueue(scope);
    let pending = 0;
    let failed = 0;
    for (const item of items) {
        if (item.status === 'failed') failed += 1;
        else pending += 1;
    }
    return { pending, failed, total: items.length };
}

export type { QueuedSubmission, SubmitResult };
