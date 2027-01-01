import { t } from './i18n';
import { api } from './client';
import { endpoints } from './business';
import { safeExternalUrl } from './util';

function isSafeDownloadUrl(raw: string): boolean {
    if (raw.includes('\\')) return false;
    if (safeExternalUrl(raw)) return true;
    try {
        const url = new URL(raw, window.location.origin);
        return url.origin === window.location.origin && (url.protocol === 'https:' || url.protocol === 'http:');
    } catch {
        return false;
    }
}

function triggerAnchor(href: string, filename?: string): void {
    const anchor = document.createElement('a');
    anchor.href = href;
    anchor.rel = 'noopener noreferrer';
    if (filename) anchor.download = filename;
    else anchor.target = '_blank';
    anchor.style.display = 'none';
    document.body.appendChild(anchor);
    anchor.click();
    document.body.removeChild(anchor);
}

/**
 * Authenticated attachment download: fetches with the bearer token, then either
 * saves the binary blob or follows a validated signed URL.
 */
export async function downloadAttachment(id: number, fallbackName = 'attachment'): Promise<void> {
    const result = await api.download(endpoints.attachmentDownload(id));
    if (result.blob) {
        const url = URL.createObjectURL(result.blob);
        triggerAnchor(url, result.filename || fallbackName);
        window.setTimeout(() => URL.revokeObjectURL(url), 10000);
        return;
    }
    if (result.json !== undefined) {
        const obj = result.json && typeof result.json === 'object' ? (result.json as Record<string, unknown>) : {};
        const url = typeof obj.url === 'string' ? obj.url.trim() : '';
        if (url === '' || !isSafeDownloadUrl(url)) {
            throw new Error(t('Download URL is invalid or untrusted'));
        }
        triggerAnchor(url, url.startsWith('blob:') || /^https?:\/\//i.test(url) ? undefined : fallbackName || result.filename);
        return;
    }
    throw new Error(t('Download response is empty'));
}
