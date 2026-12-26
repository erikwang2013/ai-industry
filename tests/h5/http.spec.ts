import { describe, expect, it, vi } from 'vitest';
import { ApiClient, ApiError, defaultResponseAdapter, newId, normalizeFieldErrors } from '@h5/lib/http';

function envelope(data: unknown, extra: Record<string, unknown> = {}): Response {
    return new Response(JSON.stringify({ code: 0, message: 'ok', data, request_id: 'req-1', ...extra }), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
    });
}

describe('ApiClient', () => {
    it('unwraps the success envelope and sends client headers', async () => {
        const fetchImpl = vi.fn(async () => envelope({ id: 7 }));
        const client = new ApiClient({
            baseUrl: '/api/v1',
            fetchImpl,
            getToken: () => 'secret-token',
            generateRequestId: () => 'req-fixed',
            generateIdempotencyKey: () => 'idem-fixed',
        });

        const data = await client.post<{ id: number }>('/things', { a: 1 });

        expect(data).toEqual({ id: 7 });
        expect(fetchImpl).toHaveBeenCalledTimes(1);
        const [url, init] = fetchImpl.mock.calls[0] as unknown as [string, RequestInit];
        expect(url).toBe('/api/v1/things');
        expect(init.method).toBe('POST');
        const headers = init.headers as Record<string, string>;
        expect(headers.Authorization).toBe('Bearer secret-token');
        expect(headers['X-Client']).toBe('h5');
        expect(headers['X-Request-Id']).toBe('req-fixed');
        expect(headers['Idempotency-Key']).toBe('idem-fixed');
        expect(headers['Content-Type']).toBe('application/json');
        expect(JSON.parse(String(init.body))).toEqual({ a: 1 });
    });

    it('skips Idempotency-Key on GET and encodes query parameters', async () => {
        const fetchImpl = vi.fn(async () => envelope([]));
        const client = new ApiClient({ baseUrl: '/api/v1/', fetchImpl });

        await client.get('/notifications', { query: { page: 2, unread: 1, empty: null, missing: undefined, flag: true } });

        const [url, init] = fetchImpl.mock.calls[0] as unknown as [string, RequestInit];
        expect(url).toBe('/api/v1/notifications?page=2&unread=1&flag=true');
        const headers = init.headers as Record<string, string>;
        expect(headers['Idempotency-Key']).toBeUndefined();
        expect(headers.Authorization).toBeUndefined();
    });

    it('maps error envelopes to ApiError with field errors and request id', async () => {
        const fetchImpl = vi.fn(async () => new Response(JSON.stringify({
            code: 'VALIDATION_FAILED',
            message: 'validation failed',
            errors: { name: ['名称必填', '名称太短'], ignored: [] },
            request_id: 'req-err',
        }), { status: 422, headers: { 'Content-Type': 'application/json' } }));
        const client = new ApiClient({ baseUrl: '/api/v1', fetchImpl });

        const error = await client.post('/forms/x/submit', {}).catch((err: unknown) => err);

        expect(error).toBeInstanceOf(ApiError);
        const apiError = error as ApiError;
        expect(apiError.code).toBe('VALIDATION_FAILED');
        expect(apiError.status).toBe(422);
        expect(apiError.requestId).toBe('req-err');
        expect(apiError.errors).toEqual({ name: ['名称必填', '名称太短'] });
        expect(apiError.firstError('name')).toBe('名称必填');
        expect(apiError.firstError()).toBe('名称必填');
        expect(apiError.retryable).toBe(false);
    });

    it('tolerates plain JSON responses without the envelope', async () => {
        const fetchImpl = vi.fn(async () => new Response(JSON.stringify({ ok: true }), {
            status: 200,
            headers: { 'Content-Type': 'application/json' },
        }));
        const client = new ApiClient({ baseUrl: '/api/v1', fetchImpl });

        await expect(client.get('/plain')).resolves.toEqual({ ok: true });
    });

    it('hides raw HTML error bodies behind a generic message', async () => {
        const fetchImpl = vi.fn(async () => new Response('<html><body>SQLSTATE[HY000] stack trace token=abc</body></html>', {
            status: 500,
            headers: { 'Content-Type': 'text/html' },
        }));
        const client = new ApiClient({ baseUrl: '/api/v1', fetchImpl });

        const error = await client.get('/boom').catch((err: unknown) => err);

        expect(error).toBeInstanceOf(ApiError);
        const apiError = error as ApiError;
        expect(apiError.code).toBe('HTTP_500');
        expect(apiError.message).not.toContain('SQLSTATE');
        expect(apiError.message).not.toContain('token');
        expect(apiError.retryable).toBe(true);
    });

    it('turns fetch rejections into retryable NETWORK_ERROR without leaking the token', async () => {
        const fetchImpl = vi.fn(async () => {
            throw new TypeError('Failed to fetch Bearer secret-token');
        });
        const client = new ApiClient({ baseUrl: '/api/v1', fetchImpl, getToken: () => 'secret-token' });

        const error = await client.get('/x').catch((err: unknown) => err);

        expect(error).toBeInstanceOf(ApiError);
        const apiError = error as ApiError;
        expect(apiError.code).toBe('NETWORK_ERROR');
        expect(apiError.status).toBe(0);
        expect(apiError.retryable).toBe(true);
        expect(apiError.message).not.toContain('secret-token');
    });

    it('maps aborted requests to TIMEOUT', async () => {
        const fetchImpl = vi.fn((_url: RequestInfo | URL, init?: RequestInit) => new Promise<Response>((_resolve, reject) => {
            init?.signal?.addEventListener('abort', () => {
                const abortError = new Error('aborted');
                abortError.name = 'AbortError';
                reject(abortError);
            });
        }));
        const client = new ApiClient({ baseUrl: '/api/v1', fetchImpl: fetchImpl as unknown as typeof fetch, timeoutMs: 5 });

        const error = await client.get('/slow').catch((err: unknown) => err);

        expect(error).toBeInstanceOf(ApiError);
        expect((error as ApiError).code).toBe('TIMEOUT');
        expect((error as ApiError).status).toBe(0);
    });

    it('invokes onUnauthorized on 401 except for login and skipAuthHandler calls', async () => {
        const unauthorized = vi.fn();
        const makeFetch = () => vi.fn(async () => new Response(JSON.stringify({
            code: 'UNAUTHENTICATED',
            message: '登录已失效',
            data: null,
        }), { status: 401, headers: { 'Content-Type': 'application/json' } }));

        const client = new ApiClient({ baseUrl: '/api/v1', fetchImpl: makeFetch(), onUnauthorized: unauthorized });
        await client.get('/me').catch(() => undefined);
        expect(unauthorized).toHaveBeenCalledTimes(1);

        await client.post('/auth/login', {}).catch(() => undefined);
        expect(unauthorized).toHaveBeenCalledTimes(1);

        await client.post('/auth/logout', undefined, { skipAuthHandler: true }).catch(() => undefined);
        expect(unauthorized).toHaveBeenCalledTimes(1);
    });

    it('exposes the token safely for attachment presign flows', () => {
        const client = new ApiClient({ getToken: () => 'tok' });
        expect(client.getTokenSafe()).toBe('tok');
        expect(new ApiClient().getTokenSafe()).toBeNull();
    });

    it('normalizes field errors from arrays and strings', () => {
        expect(normalizeFieldErrors({
            a: ['x', '', 3],
            b: 'y',
            c: [],
            d: null,
        })).toEqual({ a: ['x'], b: ['y'] });
        expect(normalizeFieldErrors('nope')).toEqual({});
        expect(normalizeFieldErrors(null)).toEqual({});
    });

    it('generates prefixed unique ids', () => {
        const a = newId('idem');
        const b = newId('idem');
        expect(a.startsWith('idem-')).toBe(true);
        expect(a).not.toBe(b);
    });

    it('default adapter tolerates request_id-only envelopes', () => {
        const result = defaultResponseAdapter({ data: { x: 1 }, request_id: 'r' }, 200);
        expect(result).toEqual({ ok: true, data: { x: 1 }, requestId: 'r' });
    });
});
