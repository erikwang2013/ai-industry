import { describe, expect, it, vi } from 'vitest';
import { cameraAvailable, mapCameraError, parseScanInput } from '@h5/lib/barcode';
import { fitWithin } from '@h5/lib/image';

describe('parseScanInput', () => {
    it('trims plain barcode text', () => {
        expect(parseScanInput('  SN-2026-001  ')).toEqual({ code: 'SN-2026-001', source: 'text', error: null });
    });

    it('extracts the code from QR URLs via known query keys', () => {
        expect(parseScanInput('https://mes.example.com/scan?code=MAT-88&foo=1')).toEqual({
            code: 'MAT-88',
            source: 'url',
            error: null,
        });
        expect(parseScanInput('https://mes.example.com/scan?sn=SN%2F9')).toEqual({
            code: 'SN/9',
            source: 'url',
            error: null,
        });
    });

    it('falls back to the last URL path segment', () => {
        expect(parseScanInput('https://mes.example.com/qr/ORDER-2026-7')).toEqual({
            code: 'ORDER-2026-7',
            source: 'url',
            error: null,
        });
        expect(parseScanInput('/h5/scan/DEV%2001')).toEqual({ code: 'DEV 01', source: 'url', error: null });
    });

    it('rejects empty, control-character and oversized input', () => {
        expect(parseScanInput('   ').error).toContain('为空');
        expect(parseScanInput('abc\x07def').error).toContain('非法字符');
        expect(parseScanInput('x'.repeat(1025)).error).toContain('过长');
        expect(parseScanInput(`https://mes.example.com/qr/${'A'.repeat(300)}`).error).toContain('256');
    });

    it('returns an error when a URL has no usable code', () => {
        const result = parseScanInput('https://mes.example.com/');
        expect(result.code).toBe('');
        expect(result.error).toBeTruthy();
    });
});

describe('camera helpers', () => {
    it('maps permission and device failures to actionable Chinese hints', () => {
        expect(mapCameraError({ name: 'NotAllowedError' })).toContain('摄像头权限被拒绝');
        expect(mapCameraError({ name: 'NotFoundError' })).toContain('未检测到可用摄像头');
        expect(mapCameraError({ name: 'NotReadableError' })).toContain('占用');
        expect(mapCameraError({ name: 'SecurityError' })).toContain('HTTPS');
        expect(mapCameraError(new Error('weird'))).toContain('无法打开摄像头');
        expect(mapCameraError(null)).toContain('无法打开摄像头');
    });

    it('reports native BarcodeDetector availability', () => {
        expect(cameraAvailable()).toBe(false);
        const original = Object.getOwnPropertyDescriptor(navigator, 'mediaDevices');
        Object.defineProperty(navigator, 'mediaDevices', {
            value: { getUserMedia: () => Promise.resolve(null) },
            configurable: true,
        });
        vi.stubGlobal('BarcodeDetector', class BarcodeDetector {});
        expect(cameraAvailable()).toBe(true);
        vi.unstubAllGlobals();
        if (original) {
            Object.defineProperty(navigator, 'mediaDevices', original);
        } else {
            delete (navigator as { mediaDevices?: unknown }).mediaDevices;
        }
    });
});

describe('fitWithin', () => {
    it('scales down keeping aspect ratio and never upscales', () => {
        expect(fitWithin(4000, 3000, 1600)).toEqual({ width: 1600, height: 1200 });
        expect(fitWithin(1000, 500, 1600)).toEqual({ width: 1000, height: 500 });
        expect(fitWithin(0, 100, 1600)).toEqual({ width: 0, height: 0 });
        expect(fitWithin(1, 10000, 1600)).toEqual({ width: 1, height: 1600 });
    });
});
