import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    DRAFT_TTL_MS,
    MAX_QUEUE_ITEMS,
    clearDraft,
    clearScope,
    clearStoredSession,
    draftKey,
    enqueueSubmission,
    listDrafts,
    loadDraft,
    loadQueue,
    purgeOtherScopes,
    queueStorageKey,
    readSession,
    removeQueueItem,
    saveDraft,
    saveQueue,
    updateQueueItem,
    userScope,
    writeSession,
    type QueuedSubmission,
} from '@h5/lib/storage';

function queueItem(scope: string, patch: Partial<QueuedSubmission> = {}): QueuedSubmission {
    return {
        id: `q-${Math.random().toString(36).slice(2)}`,
        scope,
        formCode: 'leave',
        values: { reason: 'x' },
        action: 'submit',
        recordId: null,
        version: null,
        idempotencyKey: `idem-${Math.random().toString(36).slice(2)}`,
        createdAt: Date.now(),
        attempts: 0,
        status: 'pending',
        ...patch,
    };
}

describe('storage scoping', () => {
    beforeEach(() => {
        localStorage.clear();
        sessionStorage.clear();
    });

    it('builds tenant:user scopes and sanitizes unsafe characters', () => {
        expect(userScope({ id: 5, tenant_id: 2 })).toBe('2:5');
        expect(userScope({ id: 5, tenant_code: 't/1 x' })).toBe('t_1_x:5');
        expect(userScope(null)).toBe('0:anon');
        expect(userScope({ id: 1, tenant_id: 2 })).not.toBe(userScope({ id: 1, tenant_id: 3 }));
    });

    it('saves, restores and clears drafts per scope', () => {
        const scope = '2:5';
        const key = saveDraft(scope, 'leave', null, { reason: '年假', days: 2 });
        expect(key).toBe(draftKey(scope, 'leave', null));
        expect(loadDraft(scope, 'leave', null)?.values).toEqual({ reason: '年假', days: 2 });
        expect(loadDraft('2:6', 'leave', null)).toBeNull();

        saveDraft(scope, 'leave', 9, { reason: '编辑' });
        const drafts = listDrafts(scope, { leave: '请假申请' });
        expect(drafts).toHaveLength(2);
        expect(drafts.map((d) => d.recordId).sort()).toEqual([null, 9].sort());
        expect(drafts.every((d) => d.formCode === 'leave' && d.formLabel === '请假申请')).toBe(true);

        clearDraft(scope, 'leave', null);
        expect(loadDraft(scope, 'leave', null)).toBeNull();
        expect(listDrafts(scope)).toHaveLength(1);
    });

    it('expires drafts after the TTL and removes corrupt entries', () => {
        const now = Date.now();
        const nowSpy = vi.spyOn(Date, 'now').mockReturnValue(now);
        const scope = '1:1';
        saveDraft(scope, 'form_a', null, { x: 1 });

        nowSpy.mockReturnValue(now + DRAFT_TTL_MS + 1);
        expect(loadDraft(scope, 'form_a', null)).toBeNull();
        expect(listDrafts(scope)).toEqual([]);

        localStorage.setItem(draftKey(scope, 'bad', null), '{not json');
        expect(loadDraft(scope, 'bad', null)).toBeNull();
        expect(localStorage.getItem(draftKey(scope, 'bad', null))).toBeNull();
        nowSpy.mockRestore();
    });

    it('keeps drafts and queues isolated by scope and purges other accounts on login', () => {
        saveDraft('2:5', 'leave', null, { a: 1 });
        saveDraft('3:6', 'leave', null, { b: 2 });
        saveQueue('2:5', [queueItem('2:5')]);
        saveQueue('3:6', [queueItem('3:6')]);

        purgeOtherScopes('2:5');
        expect(listDrafts('2:5')).toHaveLength(1);
        expect(listDrafts('3:6')).toEqual([]);
        expect(loadQueue('2:5')).toHaveLength(1);
        expect(loadQueue('3:6')).toEqual([]);

        clearScope('2:5');
        expect(listDrafts('2:5')).toEqual([]);
        expect(loadQueue('2:5')).toEqual([]);
    });
});

describe('offline queue storage', () => {
    beforeEach(() => localStorage.clear());

    it('enqueues, updates and removes items', () => {
        const scope = '2:5';
        const item = queueItem(scope);
        enqueueSubmission(item);
        expect(loadQueue(scope)).toHaveLength(1);

        updateQueueItem(scope, item.id, { attempts: 2, status: 'failed', lastError: 'bad' });
        expect(loadQueue(scope)[0]).toMatchObject({ attempts: 2, status: 'failed', lastError: 'bad' });

        removeQueueItem(scope, item.id);
        expect(loadQueue(scope)).toEqual([]);
    });

    it('deduplicates by idempotency key and enforces the queue limit', () => {
        const scope = '2:5';
        const first = queueItem(scope, { id: 'a', idempotencyKey: 'idem-1' });
        enqueueSubmission(first);
        enqueueSubmission({ ...queueItem(scope, { id: 'b', idempotencyKey: 'idem-1' }), values: { reason: 'updated' } });
        const items = loadQueue(scope);
        expect(items).toHaveLength(1);
        expect(items[0].values).toEqual({ reason: 'updated' });

        const many: QueuedSubmission[] = [];
        for (let i = 0; i < MAX_QUEUE_ITEMS; i += 1) many.push(queueItem(scope, { id: `i-${i}`, idempotencyKey: `k-${i}` }));
        saveQueue(scope, many);
        expect(loadQueue(scope)).toHaveLength(MAX_QUEUE_ITEMS);
        expect(() => enqueueSubmission(queueItem(scope))).toThrow(/上限/);
    });

    it('drops queued items belonging to a different scope', () => {
        const scope = '2:5';
        localStorage.setItem(queueStorageKey(scope), JSON.stringify([queueItem('9:9'), queueItem(scope)]));
        expect(loadQueue(scope)).toHaveLength(1);
    });
});

describe('session storage', () => {
    beforeEach(() => sessionStorage.clear());
    afterEach(() => sessionStorage.clear());

    it('round-trips a session and rejects expired or malformed values', () => {
        writeSession({ token: 't', expiresAt: new Date(Date.now() + 60000).toISOString(), user: { id: 1 } });
        expect(readSession()?.token).toBe('t');

        writeSession({ token: 't', expiresAt: new Date(Date.now() - 1000).toISOString(), user: { id: 1 } });
        expect(readSession()).toBeNull();

        sessionStorage.setItem('h5:session', '{broken');
        expect(readSession()).toBeNull();

        clearStoredSession();
        expect(readSession()).toBeNull();
    });
});
