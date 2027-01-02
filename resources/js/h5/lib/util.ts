import { t } from './i18n';
import { ApiError } from './http';

const ERROR_KEYS: Record<string, string> = {
    INVALID_CREDENTIALS: 'Incorrect username or password',
    ACCOUNT_LOCKED: 'Account locked after multiple failed sign-ins; try again later or contact your administrator',
    TENANT_REQUIRED: 'This username belongs to multiple tenants; enter the tenant code',
    TENANT_NOT_FOUND: 'Tenant not found; check the tenant code',
    TENANT_TERMINATED: 'Tenant terminated; cannot sign in',
    TENANT_INACTIVE: 'Tenant is not active; contact your administrator',
    TENANT_FROZEN: 'Tenant is frozen; write operations are unavailable',
    RATE_LIMITED: 'Too many requests; please try again later',
    UNAUTHENTICATED: 'Session expired; please sign in again',
    FORBIDDEN: 'No permission to perform this action',
    NOT_FOUND: 'Requested resource not found',
    VALIDATION_FAILED: 'Check the input',
    INVALID_TRANSITION: 'The current state has changed; refresh and try again',
    CONFLICT: 'Data has changed; refresh and try again',
    IDEMPOTENCY_IN_PROGRESS: 'The request is still processing; confirm the result later',
    INTERNAL: 'Service temporarily unavailable; please try again later',
    NETWORK_ERROR: 'Network error; check your connection and try again',
    TIMEOUT: 'Request timed out; check your network and try again',
    INVALID_OLD_PASSWORD: 'Current password is incorrect',
    PASSWORD_POLICY_VIOLATION: 'New password does not meet the password policy',
    PASSWORD_REUSED: 'New password was used recently; choose another',
    PREFERENCE_LOCKED: 'Required notifications cannot be disabled',
    SELF_APPROVAL_FORBIDDEN: 'Cannot approve your own submission',
    APPROVAL_NOT_PENDING: 'This approval has been processed or its state has changed',
    APPROVAL_NOT_FOUND: 'Approval record not found',
};

/** Reactive label map: reading a key re-evaluates t() so locale switches update live. */
export function localizedLabels(keys: Record<string, string>): Record<string, string> {
    return new Proxy({} as Record<string, string>, {
        get: (_target, prop) => (typeof prop === 'string' && keys[prop] ? t(keys[prop]) : undefined),
    });
}

export function errorMessage(error: unknown): string {
    if (error instanceof ApiError) {
        if (error.code === 'VALIDATION_FAILED') {
            const first = error.firstError();
            return first && !/^Field \[/.test(first) ? first : t('Check the input');
        }
        const key = ERROR_KEYS[error.code];
        if (key) return t(key);
        if (error.status === 423) return t('Tenant or account is locked; try again later');
        if (error.status === 429) return t(ERROR_KEYS.RATE_LIMITED);
        return error.message || t('Request failed; please try again later');
    }
    if (error instanceof Error && error.message) {
        // Never surface raw stack traces or request dumps.
        return error.message.length <= 120 && !error.message.includes('\n') ? error.message : t('Operation failed; please try again later');
    }
    return t('Operation failed; please try again later');
}

/** Strip the /h5 mount prefix so links can be passed to vue-router (base /h5/). */
export function toRouterPath(path: string): string {
    if (path === '/h5' || path === '/h5/') return '/todos';
    if (path.startsWith('/h5/')) return path.slice(3);
    return path;
}

/** Only allow same-app absolute paths for redirects and router navigation. */
export function safeInternalPath(raw: unknown): string | null {
    if (typeof raw !== 'string') return null;
    const value = raw.trim();
    if (value === '' || !value.startsWith('/')) return null;
    if (value.startsWith('//') || value.includes('\\') || /[\x00-\x1f\x7f]/.test(value)) return null;
    const stripped = toRouterPath(value);
    if (!stripped.startsWith('/') || stripped.startsWith('//')) return null;
    return stripped;
}

export function currentOrigin(): string {
    return typeof window !== 'undefined' && window.location ? window.location.origin : '';
}

/** Extract a safe in-app path from a URL (same-origin absolute or relative). */
export function internalPathFromUrl(raw: unknown): string | null {
    if (typeof raw !== 'string') return null;
    const value = raw.trim();
    if (value === '') return null;
    if (value.startsWith('/')) return safeInternalPath(value);
    try {
        const url = new URL(value);
        if (url.origin !== currentOrigin()) return null;
        return safeInternalPath(`${url.pathname}${url.search}${url.hash}`);
    } catch {
        return null;
    }
}

/** External links must be HTTPS; rejects javascript:, data:, protocol-relative, etc. */
export function safeExternalUrl(raw: unknown): string | null {
    if (typeof raw !== 'string') return null;
    const value = raw.trim();
    if (value === '') return null;
    try {
        const url = new URL(value);
        if (url.protocol !== 'https:') return null;
        return url.href;
    } catch {
        return null;
    }
}

export function formatDateTime(value: unknown, timezone?: string | null): string {
    if (value === null || value === undefined || value === '') return '—';
    if (typeof value === 'number') {
        return formatDateObject(new Date(value * (value < 1e12 ? 1000 : 1)), timezone);
    }
    if (typeof value !== 'string') return String(value);
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return value;
    return formatDateObject(date, timezone);
}

function formatDateObject(date: Date, timezone?: string | null): string {
    const options: Intl.DateTimeFormatOptions = {
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    };
    if (timezone) options.timeZone = timezone;
    try {
        const parts = new Intl.DateTimeFormat('zh-CN', options).formatToParts(date);
        const get = (type: string) => parts.find((part) => part.type === type)?.value ?? '';
        return `${get('year')}-${get('month')}-${get('day')} ${get('hour')}:${get('minute')}`;
    } catch {
        const pad = (n: number) => String(n).padStart(2, '0');
        return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`;
    }
}

const CHANNEL_KEYS: Record<string, string> = {
    inapp: 'In-app Message',
    wecom: 'WeCom',
    wechat: 'WeChat Service Account',
    smtp: 'Mail',
    sms: 'SMS',
};

const APPROVAL_STATUS_KEYS: Record<string, string> = {
    not_required: 'No approval required',
    pending: 'Pending Approval',
    approved: 'Approved',
    rejected: 'Rejected',
    withdrawn: 'Withdrawn',
    transferred: 'Transferred',
    processed: 'Processed',
    expired: 'Expired',
};

const TIMEOUT_KEYS: Record<string, string> = {
    ok: 'Normal',
    remind_due: 'Reminder Due',
    escalate_due: 'Pending Upgrade',
};

export const CHANNEL_LABELS = localizedLabels(CHANNEL_KEYS);
export const APPROVAL_STATUS_LABELS = localizedLabels(APPROVAL_STATUS_KEYS);
export const TIMEOUT_LABELS = localizedLabels(TIMEOUT_KEYS);

export function statusLabel(status: unknown): string {
    if (typeof status !== 'string' || status === '') return t('Unknown status');
    return APPROVAL_STATUS_LABELS[status] ?? status;
}

export function channelLabel(channel: unknown): string {
    if (typeof channel !== 'string' || channel === '') return t('Not specified');
    return CHANNEL_LABELS[channel] ?? channel;
}

export function timeoutLabel(state: unknown): string {
    if (typeof state !== 'string' || state === '') return '';
    return TIMEOUT_LABELS[state] ?? state;
}

export function formatBytes(bytes: unknown): string {
    if (typeof bytes !== 'number' || !Number.isFinite(bytes) || bytes < 0) return '';
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

/** Camera / getUserMedia / BarcodeDetector need a secure context (HTTPS or localhost). */
export function isSecureCameraContext(): boolean {
    if (typeof window === 'undefined') return false;
    if (window.isSecureContext) return true;
    const { protocol, hostname } = window.location;
    return protocol === 'https:' || hostname === 'localhost' || hostname === '127.0.0.1';
}

export function isOnline(): boolean {
    return typeof navigator === 'undefined' || navigator.onLine !== false;
}

export function friendlyDataError(error: unknown): string {
    const message = errorMessage(error);
    return message;
}

export const PASSWORD_MIN_LENGTH = 10;
export const PASSWORD_MIN_CATEGORIES = 3;
export const PASSWORD_HISTORY = 3;

/** Mirror backend PasswordPolicy so users see errors before the round trip. */
export function passwordPolicyError(password: string): string | null {
    if ([...password].length < PASSWORD_MIN_LENGTH) {
        return t('Password must be at least {0} characters', [PASSWORD_MIN_LENGTH]);
    }
    let categories = 0;
    if (/[A-Z]/.test(password)) categories += 1;
    if (/[a-z]/.test(password)) categories += 1;
    if (/[0-9]/.test(password)) categories += 1;
    if (/[^A-Za-z0-9]/.test(password)) categories += 1;
    if (categories < PASSWORD_MIN_CATEGORIES) {
        return t('Password must include at least {0} of uppercase, lowercase, digits and symbols', [PASSWORD_MIN_CATEGORIES]);
    }
    return null;
}
