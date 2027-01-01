import { ref } from 'vue';
import zhCN from './i18n-zh-CN';

export type Locale = 'en' | 'zh-CN';

export const SUPPORTED_LOCALES: ReadonlyArray<{ code: Locale; label: string }> = [
    { code: 'en', label: 'English' },
    { code: 'zh-CN', label: '\u4e2d\u6587' },
];

const STORAGE_KEY = 'h5.locale';

export function normalizeLocale(input: string | null | undefined): Locale | null {
    if (!input) return null;
    const value = input.trim().toLowerCase();
    if (value === '') return null;
    if (value.startsWith('zh')) return 'zh-CN';
    if (value.startsWith('en')) return 'en';
    return null;
}

function detectLocale(): Locale {
    try {
        if (typeof localStorage !== 'undefined') {
            const stored = normalizeLocale(localStorage.getItem(STORAGE_KEY));
            if (stored) return stored;
        }
    } catch {
        // Storage may be unavailable (private mode); fall back to browser language.
    }
    if (typeof navigator !== 'undefined') {
        const fromNavigator = normalizeLocale(navigator.language);
        if (fromNavigator) return fromNavigator;
    }
    return 'en';
}

export const locale = ref<Locale>(detectLocale());

if (typeof document !== 'undefined') {
    document.documentElement.lang = locale.value;
}

export function getLocale(): Locale {
    return locale.value;
}

/** Locale header value accepted by the Laravel SetLocale middleware. */
export function apiLocale(): string {
    return locale.value === 'zh-CN' ? 'zh_CN' : 'en';
}

export function setLocale(next: string, persist = true): Locale {
    const normalized = normalizeLocale(next) ?? 'en';
    locale.value = normalized;
    if (persist) {
        try {
            if (typeof localStorage !== 'undefined') localStorage.setItem(STORAGE_KEY, normalized);
        } catch {
            // Ignore storage failures; the in-memory locale still switches.
        }
    }
    if (typeof document !== 'undefined') document.documentElement.lang = normalized;
    if (persist && typeof window !== 'undefined') {
        window.dispatchEvent(new CustomEvent('h5:locale-changed', { detail: normalized }));
    }
    return normalized;
}

export function t(
    key: string,
    params?: Record<string, string | number> | Array<string | number>,
): string {
    const template = locale.value === 'zh-CN' ? (zhCN[key] ?? key) : key;
    if (!params) return template;
    if (Array.isArray(params)) {
        return template.replace(/\{(\d+)\}/g, (match, index: string) =>
            Object.prototype.hasOwnProperty.call(params, Number(index)) ? String(params[Number(index)]) : match,
        );
    }
    return template.replace(/\{([a-zA-Z0-9_]+)\}/g, (match, name: string) =>
        Object.prototype.hasOwnProperty.call(params, name) ? String(params[name]) : match,
    );
}
