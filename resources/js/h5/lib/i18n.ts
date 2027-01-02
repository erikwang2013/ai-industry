import { ref } from 'vue';

export type Locale = 'en' | 'zh-CN';

let dictionary: Record<string, string> | null = null;
let dictionaryLoad: Promise<void> | null = null;
export const revision = ref(0);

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

export function hasStoredLocale(): boolean {
    try {
        return typeof localStorage !== 'undefined' && normalizeLocale(localStorage.getItem(STORAGE_KEY)) !== null;
    } catch {
        return false;
    }
}

/** Load the zh-CN dictionary chunk on demand so English users never download it. */
export async function preloadLocale(next: string): Promise<void> {
    const normalized = normalizeLocale(next) ?? 'en';
    if (normalized !== 'zh-CN' || dictionary !== null) return;
    if (dictionaryLoad === null) {
        dictionaryLoad = import('./i18n-zh-CN')
            .then((mod) => {
                dictionary = mod.default;
                revision.value += 1;
            })
            .catch(() => {
                // Dictionary chunk failed to load; English source keys stay usable.
            })
            .finally(() => {
                dictionaryLoad = null;
            });
    }
    await dictionaryLoad;
}

/** Test helper: inject a dictionary without waiting for the dynamic import. */
export function primeTranslations(entries: Record<string, string>): void {
    dictionary = entries;
    revision.value += 1;
}

/** Locale header value accepted by the Laravel SetLocale middleware. */
export function apiLocale(): string {
    return locale.value === 'zh-CN' ? 'zh_CN' : 'en';
}

export function setLocale(next: string, persist = true): Locale {
    const normalized = normalizeLocale(next) ?? 'en';
    if (normalized === 'zh-CN' && dictionary === null) void preloadLocale('zh-CN');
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
    void revision.value;
    const template = locale.value === 'zh-CN' ? (dictionary?.[key] ?? key) : key;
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
