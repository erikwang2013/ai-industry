export interface H5RuntimeConfig {
    apiBaseUrl: string;
    version: string;
    /** Flat form fields by default; 'wrapped' sends {data, action, version, record_id}. */
    submitStyle: 'flat' | 'wrapped';
}

declare global {
    interface Window {
        __H5_CONFIG__?: Partial<H5RuntimeConfig>;
    }
}

export function getRuntimeConfig(): H5RuntimeConfig {
    const raw = typeof window !== 'undefined' ? window.__H5_CONFIG__ : undefined;
    let base = typeof raw?.apiBaseUrl === 'string' ? raw.apiBaseUrl.trim().replace(/\/+$/, '') : '/api/v1';
    const validBase = base.startsWith('/') && !base.startsWith('//')
        ? true
        : /^https?:\/\//i.test(base);
    if (!validBase || base === '') base = '/api/v1';
    return {
        apiBaseUrl: base,
        version: typeof raw?.version === 'string' && raw.version ? raw.version : '1.0.0',
        submitStyle: raw?.submitStyle === 'wrapped' ? 'wrapped' : 'flat',
    };
}
