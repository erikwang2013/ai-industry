<script setup lang="ts">
import { t } from '../lib/i18n';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { mapCameraError, parseScanInput } from '../lib/barcode';
import { isSecureCameraContext } from '../lib/util';

interface DetectedBarcode {
    rawValue: string;
}

interface BarcodeDetectorLike {
    detect(source: CanvasImageSource): Promise<DetectedBarcode[]>;
}

type BarcodeDetectorCtor = new (options?: { formats?: string[] }) => BarcodeDetectorLike;

const emit = defineEmits<{ detected: [code: string] }>();

function getDetectorCtor(): BarcodeDetectorCtor | null {
    if (typeof window === 'undefined') return null;
    const ctor = (window as unknown as { BarcodeDetector?: BarcodeDetectorCtor }).BarcodeDetector;
    return typeof ctor === 'function' ? ctor : null;
}

const videoEl = ref<HTMLVideoElement | null>(null);
const photoInput = ref<HTMLInputElement | null>(null);
const secure = isSecureCameraContext();
const hasDetector = getDetectorCtor() !== null;
const canCamera = secure && hasDetector && typeof navigator !== 'undefined' && Boolean(navigator.mediaDevices?.getUserMedia);

const cameraActive = ref(false);
const cameraBusy = ref(false);
const photoBusy = ref(false);
const panelError = ref('');
const manualInput = ref('');
const manualError = ref('');

let stream: MediaStream | null = null;
let detector: BarcodeDetectorLike | null = null;
let timer: number | null = null;
let detecting = false;

const cameraHint = computed(() => {
    if (!secure) return t('Not in a secure HTTPS context; the browser blocks camera access. Use HTTPS or enter codes manually.');
    if (!hasDetector) return t('This browser does not support native barcode scanning; enter the code manually or scan with the system camera and paste it.');
    if (!navigator.mediaDevices?.getUserMedia) return t('This browser cannot access the camera; enter the code manually.');
    return '';
});

function clearTimer(): void {
    if (timer !== null) {
        window.clearTimeout(timer);
        timer = null;
    }
}

function stopCamera(): void {
    clearTimer();
    if (stream) {
        for (const track of stream.getTracks()) track.stop();
        stream = null;
    }
    if (videoEl.value) {
        videoEl.value.pause?.();
        videoEl.value.srcObject = null;
    }
    cameraActive.value = false;
    detecting = false;
}

function acceptRaw(raw: string): boolean {
    const parsed = parseScanInput(raw);
    if (parsed.error) {
        panelError.value = parsed.error;
        return false;
    }
    panelError.value = '';
    manualError.value = '';
    emit('detected', parsed.code);
    return true;
}

async function tick(): Promise<void> {
    if (!cameraActive.value || !detector) return;
    const video = videoEl.value;
    if (video && !detecting && video.readyState >= 2 && video.videoWidth > 0) {
        detecting = true;
        try {
            const codes = await detector.detect(video);
            const value = codes.find((item) => typeof item.rawValue === 'string' && item.rawValue.trim() !== '')?.rawValue;
            detecting = false;
            if (value) {
                stopCamera();
                acceptRaw(value);
                return;
            }
        } catch {
            detecting = false;
        }
    }
    if (cameraActive.value) {
        timer = window.setTimeout(() => {
            void tick();
        }, 250);
    }
}

async function startCamera(): Promise<void> {
    panelError.value = '';
    if (!secure) {
        panelError.value = cameraHint.value;
        return;
    }
    const Ctor = getDetectorCtor();
    if (!Ctor) {
        panelError.value = cameraHint.value;
        return;
    }
    if (!navigator.mediaDevices?.getUserMedia) {
        panelError.value = cameraHint.value;
        return;
    }
    cameraBusy.value = true;
    try {
        stream = await navigator.mediaDevices.getUserMedia({
            video: { facingMode: { ideal: 'environment' } },
            audio: false,
        });
        try {
            detector = new Ctor({ formats: ['qr_code', 'code_128', 'code_39', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'itf', 'data_matrix'] });
        } catch {
            detector = new Ctor();
        }
        const video = videoEl.value;
        if (!video) throw new Error('video element missing');
        video.setAttribute('playsinline', 'true');
        video.muted = true;
        video.srcObject = stream;
        await video.play();
        cameraActive.value = true;
        void tick();
    } catch (error) {
        stopCamera();
        panelError.value = mapCameraError(error);
    } finally {
        cameraBusy.value = false;
    }
}

function submitManual(): void {
    const parsed = parseScanInput(manualInput.value);
    if (parsed.error) {
        manualError.value = parsed.error;
        return;
    }
    acceptRaw(manualInput.value);
}

async function onPhotoChange(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    const Ctor = getDetectorCtor();
    if (!Ctor) {
        panelError.value = cameraHint.value;
        return;
    }
    panelError.value = '';
    photoBusy.value = true;
    try {
        let source: CanvasImageSource;
        if (typeof createImageBitmap === 'function') {
            source = await createImageBitmap(file);
        } else {
            source = await new Promise<HTMLImageElement>((resolve, reject) => {
                const url = URL.createObjectURL(file);
                const img = new Image();
                img.onload = () => {
                    URL.revokeObjectURL(url);
                    resolve(img);
                };
                img.onerror = () => {
                    URL.revokeObjectURL(url);
                    reject(new Error('decode failed'));
                };
                img.src = url;
            });
        }
        let localDetector: BarcodeDetectorLike;
        try {
            localDetector = new Ctor({ formats: ['qr_code', 'code_128', 'code_39', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'itf', 'data_matrix'] });
        } catch {
            localDetector = new Ctor();
        }
        const codes = await localDetector.detect(source);
        const value = codes.find((item) => typeof item.rawValue === 'string' && item.rawValue.trim() !== '')?.rawValue;
        if (!value) {
            panelError.value = t('Unable to recognize a barcode/QR code from the photo; retake or enter the code manually');
            return;
        }
        acceptRaw(value);
    } catch {
        panelError.value = t('Photo recognition failed; retake the photo or enter the code manually');
    } finally {
        photoBusy.value = false;
    }
}

function handleVisibilityChange(): void {
    if (document.visibilityState === 'hidden' && cameraActive.value) {
        stopCamera();
    }
}

onMounted(() => {
    document.addEventListener('visibilitychange', handleVisibilityChange);
});

onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', handleVisibilityChange);
    stopCamera();
});
</script>

<template>
    <div class="card">
        <div class="scanner-stage" :aria-label="t('Scanner viewfinder')">
            <video v-show="cameraActive" ref="videoEl" playsinline muted :aria-label="t('Camera preview')"></video>
            <div v-if="!cameraActive" style="text-align: center; padding: 16px">
                <div style="font-size: 34px; line-height: 1.2">▣</div>
                <p style="font-size: 13px; margin-top: 6px">{{ t('Place the barcode / QR code inside the frame') }}</p>
            </div>
            <div v-if="cameraActive" class="scanner-frame" aria-hidden="true"></div>
        </div>

        <p v-if="cameraHint" class="banner banner-warning" role="status" style="margin-top: 10px; margin-bottom: 0">{{ cameraHint }}</p>
        <p v-if="panelError" class="banner banner-danger" role="alert" style="margin-top: 10px; margin-bottom: 0">{{ panelError }}</p>

        <div class="btn-row" style="margin-top: 12px">
            <button
                v-if="canCamera && !cameraActive"
                type="button"
                class="btn btn-primary"
                :disabled="cameraBusy"
                @click="startCamera"
            >
                {{ cameraBusy ? t('Opening camera…') : t('Start camera scanning') }}
            </button>
            <button v-if="cameraActive" type="button" class="btn btn-secondary" @click="stopCamera">{{ t('Stop Scanning') }}</button>
            <button
                v-if="hasDetector"
                type="button"
                class="btn btn-secondary"
                :disabled="photoBusy"
                @click="photoInput?.click()"
            >
                {{ photoBusy ? t('Recognizing…') : t('Scan Photo') }}
            </button>
        </div>
        <input
            ref="photoInput"
            class="sr-only"
            type="file"
            accept="image/*"
            capture="environment"
            tabindex="-1"
            aria-hidden="true"
            @change="onPhotoChange"
        />

        <div class="form-group" style="margin-top: 14px; margin-bottom: 0">
            <label class="form-label" for="scan-manual-input">{{ t('Enter / Paste Code') }}</label>
            <div class="input-with-btn">
                <input
                    id="scan-manual-input"
                    v-model="manualInput"
                    class="input"
                    :class="{ 'has-error': Boolean(manualError) }"
                    type="text"
                    inputmode="text"
                    autocomplete="off"
                    :placeholder="t('Enter barcode, document number or QR content')"
                    @keydown.enter.prevent="submitManual"
                />
                <button type="button" class="btn btn-primary btn-sm" @click="submitManual">{{ t('Recognize') }}</button>
            </div>
            <p v-if="manualError" class="field-error" role="alert">{{ manualError }}</p>
        </div>
    </div>
</template>
