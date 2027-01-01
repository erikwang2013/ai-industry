import { apiLocale, t } from './i18n';
/**
 * Lightweight fetch wrapper for the H5 API client.
 *
 * - Uniform envelope parsing (design 03: {code, message, data, request_id}).
 * - Injectable base URL, fetch implementation and response adapter so the UI
 *   can be integrated against backend contracts that land separately.
 * - Adds X-Request-Id / X-Client / Idempotency-Key headers; never logs tokens.
 */

export type QueryValue = string | number | boolean | null | undefined;

export interface AdapterResponse {
    get(name: string): string | null;
}

export interface AdaptedError {
    code: string;
    message: string;
    errors?: Record<string, unknown>;
    requestId?: string;
}

export interface AdaptedResult {
    ok: boolean;
    data?: unknown;
    requestId?: string;
    error?: AdaptedError;
}

export type ResponseAdapter = (
    raw: unknown,
    status: number,
    response?: AdapterResponse,
) => AdaptedResult;

export interface RequestOptions {
    method?: string;
    query?: Record<string, QueryValue>;
    body?: unknown;
    headers?: Record<string, string>;
    token?: string | null;
    skipAuth?: boolean;
    skipAuthHandler?: boolean;
    idempotencyKey?: string | null;
    timeoutMs?: number;
    signal?: AbortSignal;
    raw?: boolean;
}

export interface UploadOptions {
    onProgress?: (percent: number) => void;
    token?: string | null;
    idempotencyKey?: string | null;
    headers?: Record<string, string>;
    timeoutMs?: number;
}

export interface ApiClientOptions {
    baseUrl?: string;
    fetchImpl?: typeof fetch;
    getToken?: () => string | null;
    onUnauthorized?: () => void;
    adapter?: ResponseAdapter;
    timeoutMs?: number;
    generateRequestId?: () => string;
    generateIdempotencyKey?: () => string;
}

export class ApiError extends Error {
    readonly status: number;
    readonly code: string;
    readonly errors: Record<string, string[]>;
    readonly requestId?: string;
    readonly retryable: boolean;

    constructor(
        code: string,
        message: string,
        status: number,
        errors: Record<string, string[]> = {},
        requestId?: string,
        retryable = false,
    ) {
        super(message || code);
        this.name = 'ApiError';
        this.status = status;
        this.code = code;
        this.errors = errors;
        this.requestId = requestId;
        this.retryable = retryable;
    }

    firstError(field?: string): string | undefined {
        if (field !== undefined) {
            return this.errors[field]?.[0];
        }
        for (const messages of Object.values(this.errors)) {
            if (messages[0]) {
                return messages[0];
            }
        }
        return undefined;
    }
}

export function newId(prefix = 'id'): string {
    const cryptoApi = typeof globalThis !== 'undefined' ? globalThis.crypto : undefined;
    if (cryptoApi && typeof cryptoApi.randomUUID === 'function') {
        return `${prefix}-${cryptoApi.randomUUID()}`;
    }
    const random = Math.random().toString(36).slice(2, 12);
    return `${prefix}-${Date.now().toString(36)}-${random}`;
}

export function normalizeFieldErrors(input: unknown): Record<string, string[]> {
    const result: Record<string, string[]> = {};

    if (!input || typeof input !== 'object' || Array.isArray(input)) {
        return result;
    }

    for (const [field, raw] of Object.entries(input as Record<string, unknown>)) {
        if (Array.isArray(raw)) {
            const messages = raw.filter((value): value is string => typeof value === 'string' && value !== '');
            if (messages.length > 0) {
                result[field] = messages;
            }
        } else if (typeof raw === 'string' && raw !== '') {
            result[field] = [raw];
        }
    }

    return result;
}

function fallbackMessage(status: number): string {
    if (status === 401) return t('Session expired; please sign in again');
    if (status === 403) return t('No permission to perform this action');
    if (status === 404) return t('Requested resource not found');
    if (status === 422) return t('Check the input');
    if (status === 429) return t('Too many requests; please try again later');
    if (status >= 500) return t('Service temporarily unavailable; please try again later');
    return t('Request failed; please try again later');
}

/** Default adapter for the design 03 API envelope. Also tolerates plain JSON bodies. */
export const defaultResponseAdapter: ResponseAdapter = (raw, status) => {
    const isObject = raw !== null && typeof raw === 'object' && !Array.isArray(raw);
    const record = isObject ? (raw as Record<string, unknown>) : null;
    const hasEnvelope = record !== null
        && ('code' in record || ('data' in record && ('message' in record || 'request_id' in record)));
    const requestId = record && typeof record.request_id === 'string' ? record.request_id : undefined;

    if (hasEnvelope && record) {
        const code = record.code;
        const success = status >= 200 && status < 300 && (code === 0 || code === '0' || code === undefined || code === null);

        if (success) {
            return { ok: true, data: record.data ?? null, requestId };
        }

        return {
            ok: false,
            requestId,
            error: {
                code: typeof code === 'string' && code !== '' ? code : `HTTP_${status}`,
                message: typeof record.message === 'string' && record.message !== ''
                    ? record.message
                    : fallbackMessage(status),
                errors: record.errors as Record<string, unknown> | undefined,
                requestId,
            },
        };
    }

    if (status >= 200 && status < 300) {
        return { ok: true, data: raw, requestId };
    }

    return {
        ok: false,
        requestId,
        error: {
            code: `HTTP_${status}`,
            message: fallbackMessage(status),
            requestId,
        },
    };
};

function isRetryableStatus(status: number): boolean {
    return status === 408 || status === 425 || status === 429 || status >= 500;
}

function buildQuery(query?: Record<string, QueryValue>): string {
    if (!query) return '';
    const params = new URLSearchParams();
    for (const [key, value] of Object.entries(query)) {
        if (value === null || value === undefined) continue;
        params.append(key, String(value));
    }
    const text = params.toString();
    return text === '' ? '' : `?${text}`;
}

async function parseBody(response: Response): Promise<unknown> {
    if (response.status === 204 || response.status === 205) {
        return null;
    }
    const text = await response.text();
    if (text.trim() === '') {
        return null;
    }
    try {
        return JSON.parse(text);
    } catch {
        // Never surface raw HTML/stack bodies to the UI.
        return null;
    }
}

export class ApiClient {
    private readonly baseUrl: string;
    private readonly fetchImpl: typeof fetch;
    private readonly adapter: ResponseAdapter;
    private readonly timeoutMs: number;
    private readonly generateRequestId: () => string;
    private readonly generateIdempotencyKey: () => string;
    private getToken: () => string | null;
    private onUnauthorized?: () => void;

    constructor(options: ApiClientOptions = {}) {
        this.baseUrl = (options.baseUrl ?? '/api/v1').replace(/\/+$/, '');
        this.fetchImpl = options.fetchImpl ?? ((...args) => globalThis.fetch(...args));
        this.adapter = options.adapter ?? defaultResponseAdapter;
        this.timeoutMs = options.timeoutMs ?? 20000;
        this.generateRequestId = options.generateRequestId ?? (() => newId('req'));
        this.generateIdempotencyKey = options.generateIdempotencyKey ?? (() => newId('idem'));
        this.getToken = options.getToken ?? (() => null);
        this.onUnauthorized = options.onUnauthorized;
    }

    setUnauthorizedHandler(handler: (() => void) | undefined): void {
        this.onUnauthorized = handler;
    }

    setTokenGetter(getter: () => string | null): void {
        this.getToken = getter;
    }

    getTokenSafe(): string | null {
        return this.getToken();
    }

    url(path: string, query?: Record<string, QueryValue>): string {
        const normalizedPath = path.startsWith('/') ? path : `/${path}`;
        return `${this.baseUrl}${normalizedPath}${buildQuery(query)}`;
    }

    private buildHeaders(
        method: string,
        options: {
            token?: string | null;
            skipAuth?: boolean;
            headers?: Record<string, string>;
            idempotencyKey?: string | null;
            hasJsonBody?: boolean;
        },
    ): Record<string, string> {
        const headers: Record<string, string> = {
            Accept: 'application/json',
            'X-Request-Id': this.generateRequestId(),
            'X-Client': 'h5',
            'X-Locale': apiLocale(),
            ...(options.headers ?? {}),
        };

        if (options.hasJsonBody) {
            headers['Content-Type'] = 'application/json';
        }

        if (!options.skipAuth) {
            const token = options.token !== undefined ? options.token : this.getToken();
            if (token) {
                headers.Authorization = `Bearer ${token}`;
            }
        }

        const upper = method.toUpperCase();
        if (!['GET', 'HEAD', 'OPTIONS'].includes(upper) && options.idempotencyKey !== null) {
            headers['Idempotency-Key'] = options.idempotencyKey ?? this.generateIdempotencyKey();
        }

        return headers;
    }

    private toApiError(adapted: AdaptedResult, status: number, path: string, skipAuthHandler = false): ApiError {
        const error = adapted.error ?? { code: `HTTP_${status}`, message: fallbackMessage(status) };
        const code = error.code || `HTTP_${status}`;
        const retryable = status === 0 || isRetryableStatus(status);

        if (status === 401 && !skipAuthHandler && this.onUnauthorized && !path.endsWith('/auth/login')) {
            this.onUnauthorized();
        }

        return new ApiError(
            code,
            error.message || fallbackMessage(status),
            status,
            normalizeFieldErrors(error.errors),
            error.requestId ?? adapted.requestId,
            retryable,
        );
    }

    async request<T>(path: string, options: RequestOptions = {}): Promise<T> {
        const method = (options.method ?? 'GET').toUpperCase();
        const hasBody = options.body !== undefined && options.body !== null && method !== 'GET' && method !== 'HEAD';
        const isFormData = typeof FormData !== 'undefined' && options.body instanceof FormData;
        const headers = this.buildHeaders(method, {
            token: options.token,
            skipAuth: options.skipAuth,
            headers: options.headers,
            idempotencyKey: options.idempotencyKey,
            hasJsonBody: hasBody && !isFormData,
        });
        const url = this.url(path, options.query);

        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), options.timeoutMs ?? this.timeoutMs);
        const onExternalAbort = () => controller.abort();
        if (options.signal) {
            if (options.signal.aborted) controller.abort();
            else options.signal.addEventListener('abort', onExternalAbort, { once: true });
        }

        let response: Response;
        try {
            response = await this.fetchImpl(url, {
                method,
                headers,
                body: hasBody ? (isFormData ? options.body as BodyInit : JSON.stringify(options.body)) : undefined,
                signal: controller.signal,
                credentials: 'same-origin',
            });
        } catch (error) {
            const aborted = (error as { name?: string })?.name === 'AbortError';
            throw new ApiError(
                aborted ? 'TIMEOUT' : 'NETWORK_ERROR',
                aborted ? t('Request timed out; check your network and try again') : t('Network error; check your connection and try again'),
                0,
                {},
                undefined,
                true,
            );
        } finally {
            clearTimeout(timeout);
            options.signal?.removeEventListener('abort', onExternalAbort);
        }

        let raw: unknown = null;
        try {
            raw = await parseBody(response);
        } catch {
            raw = null;
        }

        const adapted = this.adapter(raw, response.status, { get: (name) => response.headers.get(name) });
        if (!adapted.ok) {
            throw this.toApiError(adapted, response.status, path, options.skipAuthHandler === true);
        }
        return adapted.data as T;
    }

    get<T>(path: string, options: Omit<RequestOptions, 'method' | 'body'> = {}): Promise<T> {
        return this.request<T>(path, { ...options, method: 'GET' });
    }

    post<T>(path: string, body?: unknown, options: RequestOptions = {}): Promise<T> {
        return this.request<T>(path, { ...options, method: 'POST', body });
    }

    put<T>(path: string, body?: unknown, options: RequestOptions = {}): Promise<T> {
        return this.request<T>(path, { ...options, method: 'PUT', body });
    }

    patch<T>(path: string, body?: unknown, options: RequestOptions = {}): Promise<T> {
        return this.request<T>(path, { ...options, method: 'PATCH', body });
    }

    delete<T>(path: string, options: RequestOptions = {}): Promise<T> {
        return this.request<T>(path, { ...options, method: 'DELETE' });
    }

    /**
     * Multipart upload with progress. Uses XMLHttpRequest when available
     * (fetch has no upload progress), falling back to fetch in tests/SSR.
     */
    upload<T>(path: string, formData: FormData, options: UploadOptions = {}): Promise<T> {
        if (typeof XMLHttpRequest === 'undefined') {
            return this.request<T>(path, {
                method: 'POST',
                body: formData,
                token: options.token,
                idempotencyKey: options.idempotencyKey,
                headers: options.headers,
            });
        }

        return new Promise<T>((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            const headers = this.buildHeaders('POST', {
                token: options.token,
                headers: options.headers,
                idempotencyKey: options.idempotencyKey,
                hasJsonBody: false,
            });

            xhr.open('POST', this.url(path));
            xhr.timeout = options.timeoutMs ?? this.timeoutMs;
            for (const [key, value] of Object.entries(headers)) {
                xhr.setRequestHeader(key, value);
            }

            if (xhr.upload && options.onProgress) {
                xhr.upload.onprogress = (event) => {
                    if (event.lengthComputable && event.total > 0) {
                        options.onProgress?.(Math.min(100, Math.round((event.loaded / event.total) * 100)));
                    }
                };
            }

            xhr.onload = () => {
                let raw: unknown = null;
                try {
                    raw = xhr.responseText ? JSON.parse(xhr.responseText) : null;
                } catch {
                    raw = null;
                }
                const adapterResponse: AdapterResponse = {
                    get: (name: string) => xhr.getResponseHeader(name),
                };
                const adapted = this.adapter(raw, xhr.status, adapterResponse);
                if (!adapted.ok) {
                    reject(this.toApiError(adapted, xhr.status, path));
                    return;
                }
                options.onProgress?.(100);
                resolve(adapted.data as T);
            };

            xhr.onerror = () => {
                options.onProgress?.(0);
                reject(new ApiError('NETWORK_ERROR', t('Network error; check your connection and try again'), 0, {}, undefined, true));
            };

            xhr.ontimeout = () => {
                reject(new ApiError('TIMEOUT', t('Upload timed out; check your network and try again'), 0, {}, undefined, true));
            };

            xhr.send(formData);
        });
    }

    /** Authenticated attachment download: JSON short-lived URL or binary stream. */
    async download(path: string): Promise<{ blob?: Blob; json?: unknown; filename?: string }> {
        const token = this.getToken();
        const headers: Record<string, string> = {
            Accept: 'application/json, application/octet-stream;q=0.9, */*;q=0.5',
            'X-Request-Id': this.generateRequestId(),
            'X-Client': 'h5',
        };
        if (token) headers.Authorization = `Bearer ${token}`;

        let response: Response;
        try {
            response = await this.fetchImpl(this.url(path), { method: 'GET', headers, credentials: 'same-origin' });
        } catch {
            throw new ApiError('NETWORK_ERROR', t('Network error; check your connection and try again'), 0, {}, undefined, true);
        }

        const contentType = response.headers.get('content-type') ?? '';
        if (!response.ok) {
            let raw: unknown = null;
            try {
                raw = await response.json();
            } catch {
                raw = null;
            }
            const adapted = this.adapter(raw, response.status, { get: (name) => response.headers.get(name) });
            throw this.toApiError(adapted, response.status, path);
        }

        if (contentType.includes('application/json')) {
            return { json: await response.json() };
        }

        const disposition = response.headers.get('content-disposition') ?? '';
        const match = /filename\*?=(?:UTF-8''|")?([^";]+)/i.exec(disposition);
        const filename = match ? decodeURIComponent(match[1]) : undefined;
        return { blob: await response.blob(), filename };
    }
}
