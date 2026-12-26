import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError, newId } from '@h5/lib/http';
import {
    enqueueOfflineSubmission,
    flushQueue,
    networkState,
    queueCounts,
    queueRevision,
    removeQueuedItem,
    retryQueuedItem,
} from '@h5/lib/offline';
import { clearDraft, listDrafts, loadDraft, loadQueue, saveDraft } from '@h5/lib/storage';
import type { SubmitResult } from '@h5/lib/business';

vi.mock('@h5/lib/business', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@h5/lib/business')>();
    return { ...actual, submitPayload: vi.fn() };
});

import { submitPayload } from '@h5/lib/business';

const submitMock = vi.mocked(submitPayload);

function okResult(idempotencyKey = 'idem'): SubmitResult & { idempotencyKey: string } {
    return {
        recordId: 101,
        record: { id: 101 },
        allowedActions: [],
        redirect: null,
        message: null,
        raw: {},
        idempotencyKey,
    };
}

function enqueue(scope = '2:5', overrides: Partial<Parameters<typeof enqueueOfflineSubmission>[1]> = {}) {
    return enqueueOfflineSubmission(scope, {
        formCode: 'leave',
        payload: { reason: '年假', action: 'submit' },
        action: 'submit',
        recordId: null,
        version: null,
        ...overrides,
    });
}

describe('offline queue', () => {
    beforeEach(() => {
        localStorage.clear();
        sessionStorage.clear();
        networkState.online = true;
        submitMock.mockReset();
    });

    afterEach(() => {
        networkState.online = true;
    });

    it('enqueues a pre-built payload and reports counts', () => {
        const item = enqueue('2:5', { idempotencyKey: 'idem-fixed' });
        expect(item.idempotencyKey).toBe('idem-fixed');
        expect(item.values).toEqual({ reason: '年假', action: 'submit' });
        expect(queueCounts('2:5')).toEqual({ pending: 1, failed: 0, total: 1 });
        expect(loadQueue('3:9')).toEqual([]);
    });

    it('flushes pending items with the stored idempotency key and clears the draft', async () => {
        const scope = '2:5';
        saveDraft(scope, 'leave', null, { reason: '年假' });
        const item = enqueue(scope, { idempotencyKey: 'idem-abc' });
        submitMock.mockImplementation(async (_code, _body, key) => okResult(key));
        const flushed: unknown[] = [];
        const listener = (event: Event) => flushed.push((event as CustomEvent).detail);
        window.addEventListener('h5:queue-flushed', listener);
        const before = queueRevision.value;

        const summary = await flushQueue(scope);

        window.removeEventListener('h5:queue-flushed', listener);
        expect(submitMock).toHaveBeenCalledTimes(1);
        expect(submitMock).toHaveBeenCalledWith('leave', { reason: '年假', action: 'submit' }, 'idem-abc');
        expect(summary).toMatchObject({ attempted: 1, succeeded: 1, failed: 0, remaining: 0, stopped: null });
        expect(loadQueue(scope)).toEqual([]);
        expect(loadDraft(scope, 'leave', null)).toBeNull();
        expect(flushed).toHaveLength(1);
        expect(queueRevision.value).toBeGreaterThan(before);
        expect(item.id).toBeTruthy();
    });

    it('does nothing while offline and reports stopped=offline', async () => {
        enqueue();
        networkState.online = false;
        const summary = await flushQueue('2:5');
        expect(summary.stopped).toBe('offline');
        expect(summary.remaining).toBe(1);
        expect(submitMock).not.toHaveBeenCalled();
    });

    it('marks 4xx validation failures as failed with field errors and skips them next time', async () => {
        const scope = '2:5';
        enqueue(scope);
        saveDraft(scope, 'leave', null, { reason: 'x' });
        submitMock.mockRejectedValueOnce(new ApiError('VALIDATION_FAILED', '校验失败', 422, { reason: ['事由必填'] }));

        const first = await flushQueue(scope);
        expect(first).toMatchObject({ attempted: 1, succeeded: 0, failed: 1, remaining: 1, stopped: null });
        const failed = loadQueue(scope)[0];
        expect(failed.status).toBe('failed');
        expect(failed.attempts).toBe(1);
        expect(failed.fieldErrors).toEqual({ reason: ['事由必填'] });
        expect(failed.lastError).toBe('事由必填');
        expect(queueCounts(scope)).toEqual({ pending: 0, failed: 1, total: 1 });
        expect(loadDraft(scope, 'leave', null)).not.toBeNull();

        const second = await flushQueue(scope);
        expect(second.attempted).toBe(0);
        expect(submitMock).toHaveBeenCalledTimes(1);
    });

    it('stops on transient errors and keeps the item pending for a later flush', async () => {
        const scope = '2:5';
        enqueue(scope);
        submitMock.mockRejectedValueOnce(new ApiError('INTERNAL', '服务异常', 500));
        const first = await flushQueue(scope);
        expect(first).toMatchObject({ attempted: 1, succeeded: 0, failed: 0, remaining: 1, stopped: 'network' });
        expect(loadQueue(scope)[0]).toMatchObject({ status: 'pending', attempts: 1 });

        submitMock.mockImplementationOnce(async (_code, _body, key) => okResult(key));
        const second = await flushQueue(scope);
        expect(second).toMatchObject({ attempted: 1, succeeded: 1, remaining: 0, stopped: null });
        expect(loadQueue(scope)).toEqual([]);
    });

    it('stops without discarding items on 401', async () => {
        const scope = '2:5';
        enqueue(scope);
        enqueue(scope);
        submitMock.mockRejectedValueOnce(new ApiError('UNAUTHENTICATED', '登录失效', 401));

        const summary = await flushQueue(scope);

        expect(summary.stopped).toBe('auth');
        expect(summary.remaining).toBe(2);
        expect(loadQueue(scope).every((item) => item.status === 'pending' && item.attempts === 0)).toBe(true);
        expect(submitMock).toHaveBeenCalledTimes(1);
    });

    it('retries a single failed item and lets callers remove or delete items', async () => {
        const scope = '2:5';
        const item = enqueue(scope, { idempotencyKey: 'idem-one' });
        submitMock.mockRejectedValueOnce(new ApiError('VALIDATION_FAILED', 'bad', 422, { reason: ['x'] }));
        await flushQueue(scope);
        expect(loadQueue(scope)[0].status).toBe('failed');

        submitMock.mockImplementationOnce(async (_code, _body, key) => okResult(key));
        const summary = await retryQueuedItem(scope, item.id);
        expect(summary.succeeded).toBe(1);
        expect(loadQueue(scope)).toEqual([]);

        const other = enqueue(scope, { idempotencyKey: newId('idem') });
        removeQueuedItem(scope, other.id);
        expect(loadQueue(scope)).toEqual([]);
        expect(listDrafts(scope)).toEqual([]);
        clearDraft(scope, 'leave', null);
    });
});
