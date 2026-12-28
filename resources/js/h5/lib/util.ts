import { ApiError } from './http';

const ERROR_MESSAGES: Record<string, string> = {
    INVALID_CREDENTIALS: '用户名或密码错误',
    ACCOUNT_LOCKED: '账号因多次登录失败已锁定，请稍后再试或联系管理员',
    TENANT_REQUIRED: '该用户名属于多个租户，请输入租户编码',
    TENANT_NOT_FOUND: '租户不存在，请检查租户编码',
    TENANT_TERMINATED: '租户已终止，无法登录',
    TENANT_INACTIVE: '租户未启用，请联系管理员',
    TENANT_FROZEN: '租户已冻结，暂不可执行写操作',
    RATE_LIMITED: '操作过于频繁，请稍后重试',
    UNAUTHENTICATED: '登录已失效，请重新登录',
    FORBIDDEN: '无权限执行该操作',
    NOT_FOUND: '请求的资源不存在',
    VALIDATION_FAILED: '请检查填写内容',
    INVALID_TRANSITION: '当前状态已变化，请刷新后重试',
    CONFLICT: '数据已变化，请刷新后重试',
    IDEMPOTENCY_IN_PROGRESS: '请求正在处理中，请稍后确认结果',
    INTERNAL: '服务暂时不可用，请稍后重试',
    NETWORK_ERROR: '网络异常，请检查网络后重试',
    TIMEOUT: '请求超时，请检查网络后重试',
    INVALID_OLD_PASSWORD: '当前密码不正确',
    PASSWORD_POLICY_VIOLATION: '新密码不符合密码策略',
    PASSWORD_REUSED: '新密码近期使用过，请更换其他密码',
    PREFERENCE_LOCKED: '必达通知不可关闭',
    SELF_APPROVAL_FORBIDDEN: '不能审批本人提交的申请',
    APPROVAL_NOT_PENDING: '该审批已处理或状态已变化',
    APPROVAL_NOT_FOUND: '审批记录不存在',
};

export function errorMessage(error: unknown): string {
    if (error instanceof ApiError) {
        if (error.code === 'VALIDATION_FAILED') {
            const first = error.firstError();
            return first && !/^Field \[/.test(first) ? first : '请检查填写内容';
        }
        const mapped = ERROR_MESSAGES[error.code];
        if (mapped) return mapped;
        if (error.status === 423) return '租户或账号已锁定，暂不可操作';
        if (error.status === 429) return ERROR_MESSAGES.RATE_LIMITED;
        return error.message || '请求失败，请稍后重试';
    }
    if (error instanceof Error && error.message) {
        // Never surface raw stack traces or request dumps.
        return error.message.length <= 120 && !error.message.includes('\n') ? error.message : '操作失败，请稍后重试';
    }
    return '操作失败，请稍后重试';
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

export const CHANNEL_LABELS: Record<string, string> = {
    inapp: '站内消息',
    wecom: '企业微信',
    wechat: '微信服务号',
    smtp: '邮件',
    sms: '短信',
};

export const APPROVAL_STATUS_LABELS: Record<string, string> = {
    not_required: '无需审批',
    pending: '待审批',
    approved: '已通过',
    rejected: '已驳回',
    withdrawn: '已撤回',
    transferred: '已转交',
    processed: '已处理',
    expired: '已过期',
};

export const TIMEOUT_LABELS: Record<string, string> = {
    ok: '正常',
    remind_due: '待提醒',
    escalate_due: '待升级',
};

export function statusLabel(status: unknown): string {
    if (typeof status !== 'string' || status === '') return '未知状态';
    return APPROVAL_STATUS_LABELS[status] ?? status;
}

export function channelLabel(channel: unknown): string {
    if (typeof channel !== 'string' || channel === '') return '不指定';
    return CHANNEL_LABELS[channel] ?? channel;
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
        return `密码长度至少 ${PASSWORD_MIN_LENGTH} 位`;
    }
    let categories = 0;
    if (/[A-Z]/.test(password)) categories += 1;
    if (/[a-z]/.test(password)) categories += 1;
    if (/[0-9]/.test(password)) categories += 1;
    if (/[^A-Za-z0-9]/.test(password)) categories += 1;
    if (categories < PASSWORD_MIN_CATEGORIES) {
        return `密码需包含大写字母、小写字母、数字、符号中的至少 ${PASSWORD_MIN_CATEGORIES} 类`;
    }
    return null;
}
