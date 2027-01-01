import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    buildApprovalActionBody,
    buildSubmitBody,
    canPerform,
    classifyCardType,
    filterInboxItems,
    normalizeApprovalDetail,
    normalizeApprovalItem,
    normalizeAttachment,
    normalizeManifest,
    normalizeNotification,
    normalizeOptions,
    normalizePage,
    normalizePreference,
    normalizePreferencesResponse,
    normalizeSubmitResult,
    submitForm,
    validateQuietHours,
    listNotifications,
    listOutbox,
    markAllNotificationsRead,
    markNotificationRead,
    updateNotificationPreferences,
    performApprovalAction,
    uploadAttachment,
    getFormSchema,
    endpoints,
} from '@h5/lib/business';
import { normalizeFormSchema } from '@h5/lib/form';

function envelope(data: unknown): Response {
    return new Response(JSON.stringify({ code: 0, message: 'ok', data, request_id: 'r' }), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
    });
}

describe('normalizers', () => {
    it('normalizes paginated responses from arrays and objects', () => {
        const fromArray = normalizePage([1, 2, 3, 4, 5], (n) => Number(n) * 2, 2, 2);
        expect(fromArray).toEqual({ items: [6, 8], total: 5, page: 2, perPage: 2, lastPage: 3, hasMore: true });

        const fromObject = normalizePage({
            items: [{ id: 1 }],
            total: 30,
            current_page: 1,
            per_page: 10,
            last_page: 3,
        }, (item) => (item as { id: number }).id, 1, 20);
        expect(fromObject).toEqual({ items: [1], total: 30, page: 1, perPage: 10, lastPage: 3, hasMore: true });

        const fromLaravel = normalizePage({ data: [{ id: 1 }], total: 1, current_page: 1, per_page: 20, next_page_url: null }, (item) => (item as { id: number }).id);
        expect(fromLaravel.hasMore).toBe(false);
        expect(fromLaravel.lastPage).toBe(1);

        // Without an explicit last_page, total/page_size drives the page count.
        const todos = normalizePage({ items: [{ id: 1 }], total: 45, page: 1, page_size: 20 }, (item) => (item as { id: number }).id);
        expect(todos.lastPage).toBe(3);
        expect(todos.hasMore).toBe(true);
    });

    it('normalizes manifest forms with quick entries', () => {
        const manifest = normalizeManifest({
            forms: [
                { code: 'leave', name: '请假申请', entity: 'leave_request', quick: true },
                { form_code: 'material', title: '物料入库' },
            ],
            shortcuts: [{ form_code: 'material', label: '快速入库' }],
        });
        expect(manifest.forms.map((f) => f.code)).toEqual(['leave', 'material']);
        expect(manifest.quickEntries).toEqual([{ code: 'material', label: '快速入库', entity: '' }]);

        const fallback = normalizeManifest({ forms: ['leave', { code: 'x', name: 'X', quick: true }] });
        expect(fallback.quickEntries).toEqual([{ code: 'x', label: 'X', entity: '' }]);
    });

    it('normalizes dictionary options and lookups', () => {
        expect(normalizeOptions({ data: [{ code: 'a', label: '甲' }] })).toEqual([{ code: 'a', label: '甲' }]);
        expect(normalizeOptions({ items: { annual: '年假', sick: '病假' } })).toEqual([
            { code: 'annual', label: '年假' },
            { code: 'sick', label: '病假' },
        ]);
        expect(normalizeOptions([{ value: 1, text: '一' }])).toEqual([{ code: '1', label: '一' }]);
    });

    it('normalizes submit results for flat and wrapped payloads', () => {
        const wrapped = normalizeSubmitResult({
            form_code: 'leave',
            action: { code: 'submit' },
            data: { reason: '年假' },
            idempotency_key: 'idem-1',
            result: {
                record_id: 88,
                record: { id: 88, version: 2 },
                allowed_actions: [{ code: 'print', label: '打印', url: '/h5/print/88' }],
                redirect: '/h5/todos',
                message: '提交成功',
            },
        });
        expect(wrapped.recordId).toBe(88);
        expect(wrapped.redirect).toBe('/h5/todos');
        expect(wrapped.allowedActions).toEqual([{ code: 'print', label: '打印', url: '/h5/print/88' }]);
        expect(wrapped.message).toBe('提交成功');

        const flat = normalizeSubmitResult({ record_id: 5, next_actions: ['approve'], message: null });
        expect(flat.recordId).toBe(5);
        expect(flat.allowedActions).toEqual([{ code: 'approve', label: '通过' }]);
        expect(flat.message).toBeNull();
    });

    it('normalizes attachments and rejects unsafe urls', () => {
        expect(normalizeAttachment({ id: 3, filename: 'a.pdf', size: 10, url: 'https://files.example.com/a.pdf' })).toMatchObject({
            id: 3,
            filename: 'a.pdf',
            size: 10,
            url: 'https://files.example.com/a.pdf',
        });
        expect(normalizeAttachment({ attachment: { attachment_id: 4, original_name: 'b.jpg', url: 'javascript:alert(1)' } })).toMatchObject({
            id: 4,
            filename: 'b.jpg',
            url: null,
        });
        expect(normalizeAttachment({ id: 0 })).toBeNull();
        expect(normalizeAttachment(null)).toBeNull();
    });

    it('classifies card types and normalizes approval items', () => {
        expect(classifyCardType({ card_type: 'task' })).toBe('task');
        expect(classifyCardType({ business_type: 'leave_confirm' })).toBe('confirmation');
        expect(classifyCardType({ business_type: 'leave_request' })).toBe('approval');

        const item = normalizeApprovalItem({
            business_type: 'leave_request',
            business_id: 9,
            title: '张三请假 3 天',
            summary: '年假',
            approval_status: 'pending',
            timeout_state: 'remind_due',
            submitter_name: '张三',
            node_name: '部门经理',
            submitted_at: '2026-01-01T08:00:00Z',
            version: 4,
        }, 'inbox');
        expect(item).toMatchObject({
            id: 'leave_request:9',
            businessType: 'leave_request',
            businessId: 9,
            title: '张三请假 3 天',
            statusLabel: '待审批',
            timeoutLabel: '待提醒',
            cardType: 'approval',
            cardLabel: '审批卡',
            submitterName: '张三',
            nodeName: '部门经理',
            version: 4,
            source: 'inbox',
        });

        const task = normalizeApprovalItem({ business_type: 'todo_x', business_id: 2, status: 'approved' }, 'processed');
        expect(task.cardType).toBe('task');
        expect(task.title).toBe('todo_x #2');
        expect(task.statusLabel).toBe('已通过');
        expect(filterInboxItems([item, task], 'task')).toEqual([task]);
        expect(filterInboxItems([item, task], 'all')).toHaveLength(2);
    });

    it('normalizes approval detail with diff, history and permissions', () => {
        const detail = normalizeApprovalDetail({
            business_type: 'leave_request',
            business_id: 9,
            title: '张三请假',
            approval_status: 'pending',
            version: 3,
            submitter_name: '张三',
            before: { days: 2, reason: '年假' },
            after: { days: 3, reason: '年假' },
            data: { days: 3, reason: '年假', id: 9, version: 3 },
            history: [
                { id: 1, action: 'submit', actor_name: '张三', created_at: '2026-01-01T08:00:00Z', comment: '请审批' },
                { action: 'approve', approver_name: '李四', remark: '同意', created_at: '2026-01-01T09:00:00Z' },
            ],
            available_actions: [{ code: 'approve' }, 'reject'],
            attachments: [{ id: 7, filename: '证明.pdf', url: 'https://files.example.com/7.pdf' }],
            ai_summary: '请假天数增加',
            ai_impact: '影响排班',
        }, 'leave_request', 9);

        expect(detail.subject.title).toBe('张三请假');
        expect(detail.subject.statusLabel).toBe('待审批');
        expect(detail.availableActions).toEqual(['approve', 'reject']);
        expect(detail.allowTransfer).toBe(false);
        expect(detail.allowWithdraw).toBe(false);
        expect(detail.diff).toEqual([{ field: 'days', label: 'days', before: 2, after: 3 }]);
        expect(detail.history).toHaveLength(2);
        expect(detail.history[0]).toMatchObject({ actionLabel: '提交申请', actorName: '张三', comment: '请审批' });
        expect(detail.history[1]).toMatchObject({ actionLabel: '通过', actorName: '李四', comment: '同意' });
        expect(detail.info).toEqual({ days: 3, reason: '年假' });
        expect(detail.attachments).toHaveLength(1);
        expect(detail.aiSummary).toBe('请假天数增加');
        expect(detail.aiImpact).toBe('影响排班');

        expect(canPerform(detail, 'approve')).toBe(true);
        expect(canPerform(detail, 'withdraw')).toBe(false);

        const fallback = normalizeApprovalDetail({ business_id: 1, status: 'pending' });
        expect(canPerform(fallback, 'approve')).toBe(true);
        expect(fallback.subject.businessType).toBe('unknown');
    });

    it('builds approval action bodies', () => {
        expect(buildApprovalActionBody('approve', { comment: ' 同意 ', version: 2 })).toEqual({ comment: '同意', version: 2 });
        expect(buildApprovalActionBody('reject', { comment: '   ', version: null })).toEqual({});
        expect(buildApprovalActionBody('transfer', { transferToUserId: 8, comment: '转交', version: 1 })).toEqual({
            transfer_to_user_id: 8,
            comment: '转交',
            version: 1,
        });
        expect(buildApprovalActionBody('withdraw', { comment: '撤回' })).toEqual({ comment: '撤回' });
    });

    it('normalizes notifications and preferences', () => {
        expect(normalizeNotification({ id: 1, title: '待审批', body: '内容', object_ref: 'leave_request:9', created_at: '2026-01-01T00:00:00Z' })).toMatchObject({
            id: 1,
            title: '待审批',
            objectRef: 'leave_request:9',
            objectType: '',
            isUnread: true,
        });
        expect(normalizeNotification({ id: 2, read_at: '2026-01-01T00:00:00Z', status: 'read' }).isUnread).toBe(false);
        expect(normalizeNotification({ id: 3, status: 'read' }).isUnread).toBe(false);

        const locked = normalizePreference({
            rule_node: 'approval.pending',
            label: '待审批提醒',
            mandatory: true,
            quiet_hours: { start: '22:00', end: '08:00' },
            preferred_channel: 'wecom',
            fallback_channel: 'invalid_channel',
        });
        expect(locked).toMatchObject({
            rule_node: 'approval.pending',
            mandatory: true,
            locked: true,
            subscribed: true,
            quiet_hours: { start: '22:00', end: '08:00' },
            preferred_channel: 'wecom',
            fallback_channel: 'inapp',
            label: '待审批提醒',
        });

        const badQuiet = normalizePreference({ rule_node: 'x', quiet_hours: { start: '22:00', end: '22:00' } });
        expect(badQuiet.quiet_hours).toBeNull();
        expect(normalizePreferencesResponse({ preferences: [{ rule_node: 'a' }, { rule_node: '' }] })).toHaveLength(1);
        expect(normalizePreferencesResponse({ items: [{ rule_node: 'b' }] })[0].rule_node).toBe('b');
        expect(normalizePreferencesResponse(null)).toEqual([]);
    });
});

describe('quiet hours validation', () => {
    it('validates HH:MM ranges when enabled', () => {
        expect(validateQuietHours('22:00', '08:00', false)).toBeNull();
        expect(validateQuietHours('22:00', '08:00', true)).toBeNull();
        expect(validateQuietHours('24:00', '08:00', true)).toContain('格式');
        expect(validateQuietHours('9:00', '08:00', true)).toContain('格式');
        expect(validateQuietHours('08:00', '08:00', true)).toContain('不能相同');
    });
});

describe('submit body construction', () => {
    afterEach(() => {
        delete window.__H5_CONFIG__;
    });

    it('builds flat bodies with action, version and record id, excluding readonly fields', () => {
        const schema = normalizeFormSchema({
            code: 'leave',
            fields: {
                reason: { type: 'string', required: true },
                days: { type: 'integer' },
                hidden: { type: 'string', visible_when: { field: 'days', op: 'gt', value: 10 } },
                status: { type: 'string', readonly: true },
            },
            values: { reason: '年假', days: '2', hidden: 'no', status: 'draft' },
        });
        const body = buildSubmitBody(schema, schema.values, { action: 'submit', version: 3, recordId: 9 });
        expect(body).toEqual({ reason: '年假', days: 2, action: 'submit', version: 3, record_id: 9 });
    });

    it('supports wrapped submit style from runtime config', () => {
        window.__H5_CONFIG__ = { submitStyle: 'wrapped' };
        const schema = normalizeFormSchema({ code: 'x', fields: { a: { type: 'string' } }, values: { a: '1' } });
        expect(buildSubmitBody(schema, { a: '1' }, { action: 'submit' })).toEqual({ data: { a: '1' }, action: 'submit' });
    });
});

describe('API client business calls', () => {
    let fetchMock: ReturnType<typeof vi.fn>;

    beforeEach(() => {
        fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        delete window.__H5_CONFIG__;
    });

    it('posts form submissions with Idempotency-Key and normalizes the result', async () => {
        fetchMock.mockResolvedValueOnce(envelope({ form_code: 'leave', action: 'submit', data: { record_id: 77, data: { id: 77 } } }));
        const schema = normalizeFormSchema({ code: 'leave', fields: { reason: { type: 'string' } }, version: 2, record_id: 77 });
        const result = await submitForm('leave', schema, { reason: '年假' }, { idempotencyKey: 'idem-77' });

        expect(result.recordId).toBe(77);
        const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
        expect(url).toBe('/api/v1/forms/leave/submit');
        const headers = init.headers as Record<string, string>;
        expect(headers['Idempotency-Key']).toBe('idem-77');
        expect(JSON.parse(String(init.body))).toEqual({ reason: '年假', action: 'submit', version: 2, record_id: 77 });
    });

    it('uses expected notification and preference endpoints and payloads', async () => {
        fetchMock.mockResolvedValueOnce(envelope({ items: [{ id: 1, title: '待审批', read_at: null }], total: 1, page: 1, per_page: 20, last_page: 1 }));
        const page = await listNotifications({ page: 1, perPage: 20, unread: true });
        expect(page.items[0].isUnread).toBe(true);
        const [listUrl, listInit] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
        expect(listUrl).toBe('/api/v1/notifications?page=1&per_page=20&unread=1');
        expect(listInit.method).toBe('GET');

        fetchMock.mockResolvedValueOnce(envelope({ id: 1, read_at: '2026-01-02T00:00:00Z' }));
        await expect(markNotificationRead(1)).resolves.toEqual({ id: 1, readAt: '2026-01-02T00:00:00Z' });
        expect(fetchMock.mock.calls[1][0]).toBe('/api/v1/notifications/1/read');

        fetchMock.mockResolvedValueOnce(envelope({ updated: 4 }));
        await expect(markAllNotificationsRead()).resolves.toEqual({ updated: 4 });
        expect(fetchMock.mock.calls[2][0]).toBe('/api/v1/notifications/read-all');

        fetchMock.mockResolvedValueOnce(envelope({ preferences: [{ rule_node: 'approval.pending', locked: true }] }));
        const updated = await updateNotificationPreferences([
            { rule_node: 'approval.pending', subscribed: true, quiet_hours: null, preferred_channel: 'inapp', fallback_channel: 'inapp' },
        ]);
        expect(updated?.[0].rule_node).toBe('approval.pending');
        const [prefUrl, prefInit] = fetchMock.mock.calls[3] as unknown as [string, RequestInit];
        expect(prefUrl).toBe('/api/v1/me/notification-preferences');
        expect(prefInit.method).toBe('PUT');
        expect(JSON.parse(String(prefInit.body))).toEqual({
            preferences: [{
                rule_node: 'approval.pending',
                subscribed: true,
                quiet_hours: null,
                preferred_channel: 'inapp',
                fallback_channel: 'inapp',
            }],
        });
    });

    it('posts approval actions with version and comment', async () => {
        fetchMock.mockResolvedValueOnce(envelope({ message: '已转交' }));
        const result = await performApprovalAction('leave_request', 9, 'transfer', { transferToUserId: 6, comment: '请处理', version: 3 }, 'idem-act');
        expect(result).toMatchObject({ message: '已转交', idempotencyKey: 'idem-act' });
        const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
        expect(url).toBe('/api/v1/approvals/leave_request/9/transfer');
        expect((init.headers as Record<string, string>)['Idempotency-Key']).toBe('idem-act');
        expect(JSON.parse(String(init.body))).toEqual({ transfer_to_user_id: 6, comment: '请处理', version: 3 });
    });

    it('uploads attachments via presign PUT + complete when business id is not yet known', async () => {
        fetchMock
            .mockResolvedValueOnce(envelope({
                upload_url: 'https://storage.example.com/upload/1?sig=x',
                attachment_token: 'att-token',
                expires_at: '2026-01-01T00:10:00Z',
            }))
            .mockResolvedValueOnce(new Response(null, { status: 200 }))
            .mockResolvedValueOnce(envelope({ id: 55, filename: 'photo.jpg', size: 4, mime: 'image/jpeg' }));

        const file = new File(['abcd'], 'photo.jpg', { type: 'image/jpeg' });
        const progress: number[] = [];
        const result = await uploadAttachment(file, { businessType: 'leave_request', businessId: 0, fieldCode: 'proof' }, (p) => progress.push(p));

        expect(result.id).toBe(55);
        expect(progress).toContain(100);
        const presignCall = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
        expect(presignCall[0]).toBe(`/api/v1${endpoints.attachmentPresign}`);
        expect(JSON.parse(String(presignCall[1].body))).toMatchObject({
            filename: 'photo.jpg',
            business_type: 'leave_request',
            business_id: 0,
            field_code: 'proof',
        });

        const putCall = fetchMock.mock.calls[1] as unknown as [string, RequestInit];
        expect(putCall[0]).toBe('https://storage.example.com/upload/1?sig=x');
        expect(putCall[1].method).toBe('PUT');
        // Credentials must never be forwarded to a third-party storage host.
        expect((putCall[1].headers as Record<string, string>).Authorization).toBeUndefined();

        const completeCall = fetchMock.mock.calls[2] as unknown as [string, RequestInit];
        expect(completeCall[0]).toBe(`/api/v1${endpoints.attachmentComplete}`);
        expect(JSON.parse(String(completeCall[1].body))).toMatchObject({ token: 'att-token', size_bytes: 4, sha256: expect.stringMatching(/^[0-9a-f]{64}$/) });
    });

    it('rejects unsafe presign upload urls without sending credentials', async () => {
        fetchMock.mockResolvedValueOnce(envelope({ upload_url: 'http://evil.example/upload', attachment_token: 't' }));
        const file = new File(['x'], 'x.jpg', { type: 'image/jpeg' });
        await expect(uploadAttachment(file, { businessType: 'leave_request', businessId: 0 })).rejects.toMatchObject({
            code: 'UPLOAD_INVALID_RESPONSE',
        });
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it('falls back to direct multipart when presign returns direct_upload=true', async () => {
        fetchMock.mockResolvedValueOnce(envelope({
            direct_upload: true,
            upload_url: '/api/v1/attachments',
            attachment_token: null,
            method: 'POST',
            field: 'file',
        }));
        fetchMock.mockResolvedValueOnce(envelope({ id: 77, filename: 'photo.jpg' }));
        const originalXhr = globalThis.XMLHttpRequest;
        vi.stubGlobal('XMLHttpRequest', undefined);
        const file = new File(['abcd'], 'photo.jpg', { type: 'image/jpeg' });
        try {
            const result = await uploadAttachment(file, { businessType: 'leave_request', businessId: 0 });
            expect(result.id).toBe(77);
            const directCall = fetchMock.mock.calls[1] as unknown as [string, RequestInit];
            expect(directCall[0]).toBe(`/api/v1${endpoints.attachments}`);
            expect((directCall[1].body as FormData).get('business_id')).toBe('0');
        } finally {
            globalThis.XMLHttpRequest = originalXhr;
        }
    });

    it('loads form schema with record id query', async () => {
        fetchMock.mockResolvedValueOnce(envelope({ code: 'F1', entity: 'demo_item', record: { id: 9, version: 3, title: '已存在' }, initial_values: { title: '默认值' }, fields: [] }));
        const schema = await getFormSchema('F1', 9);
        const [url] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
        expect(url).toBe('/api/v1/meta/forms/F1?id=9');
        expect(schema.recordId).toBe(9);
        expect(schema.version).toBe(3);
        expect(schema.values).toMatchObject({ title: '已存在' });
    });

    it('falls back to direct multipart upload when presign is unavailable', async () => {
        fetchMock.mockResolvedValueOnce(new Response(JSON.stringify({ code: 'NOT_FOUND', message: 'not found' }), {
            status: 404,
            headers: { 'Content-Type': 'application/json' },
        }));
        fetchMock.mockResolvedValueOnce(envelope({ id: 66, filename: 'photo.jpg' }));
        const originalXhr = globalThis.XMLHttpRequest;
        vi.stubGlobal('XMLHttpRequest', undefined);
        const file = new File(['abcd'], 'photo.jpg', { type: 'image/jpeg' });
        try {
            const result = await uploadAttachment(file, { businessType: 'leave_request', businessId: 0 });
            expect(result.id).toBe(66);
            const directCall = fetchMock.mock.calls[1] as unknown as [string, RequestInit];
            expect(directCall[0]).toBe(`/api/v1${endpoints.attachments}`);
            expect(directCall[1].body).toBeInstanceOf(FormData);
            expect((directCall[1].body as FormData).get('business_type')).toBe('leave_request');
            expect((directCall[1].body as FormData).get('business_id')).toBe('0');
        } finally {
            globalThis.XMLHttpRequest = originalXhr;
        }
    });

    it('reads backend outbox split shape, business_summary, before_after and empty available_actions', async () => {
        fetchMock.mockResolvedValueOnce(envelope({
            items: [{ business_type: 'leave_request', business_id: 9, approval_status: 'pending', title: '请假' }],
            total: 1,
            page: 1,
            page_size: 20,
            processed: [{ business_type: 'leave_request', business_id: 8, action: 'approve', acted_at: '2026-01-01T09:00:00Z' }],
        }));

        const outbox = await listOutbox({ page: 1, perPage: 20 });
        expect(outbox.submitted.items).toHaveLength(1);
        expect(outbox.submitted.items[0].title).toBe('请假');
        expect(outbox.processed.items).toHaveLength(1);
        expect(outbox.processed.items[0].status).toBe('approved');
        expect(outbox.processed.items[0].statusLabel).toBe('已通过');

        const detail = normalizeApprovalDetail({
            subject: { business_type: 'leave_request', business_id: 9, approval_status: 'pending' },
            business_summary: { title: '请假', days: 3, reason: '年假' },
            before_after: { before: { days: 2 }, after: { days: 3 } },
            available_actions: [],
        });
        expect(detail.info).toMatchObject({ days: 3, reason: '年假' });
        expect(detail.diff).toEqual([{ field: 'days', label: 'days', before: 2, after: 3 }]);
        expect(detail.availableActionsProvided).toBe(true);
        expect(canPerform(detail, 'approve')).toBe(false);
    });
});
