import { t } from './i18n';
/** Client-side photo compression before upload (keeps weak networks usable). */

export interface CompressOptions {
    maxDim?: number;
    quality?: number;
    minBytesToSkip?: number;
}

export interface Dimensions {
    width: number;
    height: number;
}

export function fitWithin(width: number, height: number, maxDim: number): Dimensions {
    if (width <= 0 || height <= 0) return { width: 0, height: 0 };
    const scale = Math.min(1, maxDim / Math.max(width, height));
    return {
        width: Math.max(1, Math.round(width * scale)),
        height: Math.max(1, Math.round(height * scale)),
    };
}

function loadImage(file: File): Promise<HTMLImageElement> {
    return new Promise((resolve, reject) => {
        const url = URL.createObjectURL(file);
        const img = new Image();
        img.onload = () => {
            URL.revokeObjectURL(url);
            resolve(img);
        };
        img.onerror = () => {
            URL.revokeObjectURL(url);
            reject(new Error(t('Failed to decode image')));
        };
        img.src = url;
    });
}

const COMPRESSIBLE = new Set(['image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'image/heic', 'image/heif']);

export async function compressImage(file: File, options: CompressOptions = {}): Promise<File> {
    const maxDim = options.maxDim ?? 1600;
    const quality = options.quality ?? 0.82;
    const minBytesToSkip = options.minBytesToSkip ?? 200 * 1024;

    if (!COMPRESSIBLE.has(file.type) || file.type === 'image/gif' || file.type === 'image/svg+xml') {
        return file;
    }
    if (typeof document === 'undefined' || typeof URL === 'undefined' || typeof URL.createObjectURL !== 'function') {
        return file;
    }

    try {
        const img = await loadImage(file);
        const target = fitWithin(img.naturalWidth || img.width, img.naturalHeight || img.height, maxDim);
        const needsResize = target.width < (img.naturalWidth || img.width) || target.height < (img.naturalHeight || img.height);
        if (!needsResize && file.size <= minBytesToSkip) return file;

        const canvas = document.createElement('canvas');
        canvas.width = target.width;
        canvas.height = target.height;
        const ctx = canvas.getContext('2d');
        if (!ctx) return file;
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, target.width, target.height);
        ctx.drawImage(img, 0, 0, target.width, target.height);
        const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
        if (!blob) return file;
        if (!needsResize && blob.size >= file.size) return file;
        const baseName = file.name.replace(/\.[A-Za-z0-9]+$/, '') || 'photo';
        return new File([blob], `${baseName}.jpg`, { type: 'image/jpeg', lastModified: Date.now() });
    } catch {
        return file;
    }
}
