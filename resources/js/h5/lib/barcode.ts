import { t } from './i18n';
/**
 * Scan input parsing: accepts raw barcode text, QR payloads that embed a URL,
 * or manual input, and extracts a stable business code.
 */

export interface ScanParseResult {
    code: string;
    source: 'url' | 'text';
    error: string | null;
}

const CODE_QUERY_KEYS = ['code', 'sn', 'id', 'no', 'barcode', 'q', 'value', 'key', 'ref'];
const MAX_LENGTH = 256;

function safeDecode(value: string): string {
    try {
        return decodeURIComponent(value);
    } catch {
        return value;
    }
}

export function parseScanInput(raw: string): ScanParseResult {
    const trimmed = (raw ?? '').trim();
    if (trimmed === '') {
        return { code: '', source: 'text', error: t('Scan result is empty; scan again or enter manually') };
    }
    if (/[\x00-\x1f\x7f]/.test(trimmed)) {
        return { code: '', source: 'text', error: t('Scan result contains illegal characters') };
    }
    if (trimmed.length > 1024) {
        return { code: '', source: 'text', error: t('Scan result is too long to recognize') };
    }

    let code = trimmed;
    let source: 'url' | 'text' = 'text';
    const looksLikeUrl = /^https?:\/\//i.test(trimmed) || (trimmed.startsWith('/') && trimmed.length > 1);

    if (looksLikeUrl) {
        source = 'url';
        try {
            const url = new URL(trimmed, 'https://h5.local');
            let extracted = '';
            for (const key of CODE_QUERY_KEYS) {
                const value = url.searchParams.get(key);
                if (value && value.trim() !== '') {
                    extracted = value.trim();
                    break;
                }
            }
            if (extracted === '') {
                const segments = url.pathname.split('/').filter(Boolean);
                const last = segments.length > 0 ? safeDecode(segments[segments.length - 1]) : '';
                if (last !== '' && /[A-Za-z0-9]/.test(last)) extracted = last;
            }
            code = extracted;
        } catch {
            // Not a parseable URL; treat as plain text.
            source = 'text';
            code = trimmed;
        }
    }

    code = safeDecode(code).trim();
    if (code === '') {
        return { code: '', source, error: t('Unable to recognize a code from the QR code') };
    }
    if (/[\x00-\x1f\x7f]/.test(code)) {
        return { code: '', source, error: t('Scan result contains illegal characters') };
    }
    if (code.length > MAX_LENGTH) {
        return { code: '', source, error: t('Scan content exceeds {0} characters', [MAX_LENGTH]) };
    }
    return { code, source, error: null };
}

export function mapCameraError(error: unknown): string {
    const name = typeof error === 'object' && error !== null && 'name' in error ? String((error as { name?: unknown }).name) : '';
    switch (name) {
        case 'NotAllowedError':
        case 'PermissionDeniedError':
            return t('Camera permission denied; allow camera access in browser settings or enter manually');
        case 'NotFoundError':
        case 'DevicesNotFoundError':
            return t('No available camera detected; enter manually');
        case 'NotReadableError':
        case 'TrackStartError':
            return t('Camera is in use by another app; close it and try again');
        case 'OverconstrainedError':
            return t('Camera does not meet the resolution requirement; enter manually');
        case 'SecurityError':
            return t('Camera is not allowed in this environment; use HTTPS or enter manually');
        default:
            return t('Unable to open the camera; enter manually');
    }
}

export function cameraAvailable(): boolean {
    return typeof navigator !== 'undefined'
        && Boolean(navigator.mediaDevices?.getUserMedia)
        && typeof window !== 'undefined'
        && ('BarcodeDetector' in window);
}
