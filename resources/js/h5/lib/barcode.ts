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
        return { code: '', source: 'text', error: '扫码内容为空，请重新扫描或手动输入' };
    }
    if (/[\x00-\x1f\x7f]/.test(trimmed)) {
        return { code: '', source: 'text', error: '扫码内容包含非法字符' };
    }
    if (trimmed.length > 1024) {
        return { code: '', source: 'text', error: '扫码内容过长，无法识别' };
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
        return { code: '', source, error: '未能从二维码中识别出编码' };
    }
    if (/[\x00-\x1f\x7f]/.test(code)) {
        return { code: '', source, error: '扫码内容包含非法字符' };
    }
    if (code.length > MAX_LENGTH) {
        return { code: '', source, error: `扫码内容超过 ${MAX_LENGTH} 个字符` };
    }
    return { code, source, error: null };
}

export function mapCameraError(error: unknown): string {
    const name = typeof error === 'object' && error !== null && 'name' in error ? String((error as { name?: unknown }).name) : '';
    switch (name) {
        case 'NotAllowedError':
        case 'PermissionDeniedError':
            return '摄像头权限被拒绝，请在浏览器设置中允许访问摄像头，或改用手动输入';
        case 'NotFoundError':
        case 'DevicesNotFoundError':
            return '未检测到可用摄像头，请改用手动输入';
        case 'NotReadableError':
        case 'TrackStartError':
            return '摄像头被其他应用占用，请关闭后重试';
        case 'OverconstrainedError':
            return '摄像头不满足当前分辨率要求，请改用手动输入';
        case 'SecurityError':
            return '当前环境不允许使用摄像头，请使用 HTTPS 访问或改用手动输入';
        default:
            return '无法打开摄像头，请改用手动输入';
    }
}

export function cameraAvailable(): boolean {
    return typeof navigator !== 'undefined'
        && Boolean(navigator.mediaDevices?.getUserMedia)
        && typeof window !== 'undefined'
        && ('BarcodeDetector' in window);
}
