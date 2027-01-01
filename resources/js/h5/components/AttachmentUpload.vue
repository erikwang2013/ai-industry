<script setup lang="ts">
import { t } from '../lib/i18n';
import { computed, reactive, ref, watch } from 'vue';
import { uploadAttachment, deleteAttachment } from '../lib/business';
import { newId } from '../lib/http';
import { downloadAttachment } from '../lib/download';
import { compressImage } from '../lib/image';
import { errorMessage, isSecureCameraContext } from '../lib/util';

interface UploadTask {
    key: string;
    name: string;
    percent: number;
    status: 'uploading' | 'error';
    error?: string;
    file: File;
}

const props = withDefaults(defineProps<{
    modelValue: number[];
    businessType: string;
    businessId?: number;
    fieldCode?: string;
    accept?: string[] | null;
    multiple?: boolean;
    maxCount?: number | null;
    disabled?: boolean;
    camera?: boolean;
}>(), {
    businessId: 0,
    fieldCode: '',
    accept: null,
    multiple: true,
    maxCount: null,
    disabled: false,
    camera: true,
});

const emit = defineEmits<{
    'update:modelValue': [value: number[]];
    'update:busy': [value: boolean];
    error: [message: string];
}>();

const fileInput = ref<HTMLInputElement | null>(null);
const captureInput = ref<HTMLInputElement | null>(null);
const tasks = ref<UploadTask[]>([]);
const ownedIds = ref<number[]>([]);
const cameraHint = ref('');
const downloadingId = ref<number | null>(null);
const confirmRemoveId = ref<number | null>(null);

const uploading = computed(() => tasks.value.some((task) => task.status === 'uploading'));
const uploadingCount = computed(() => tasks.value.filter((task) => task.status === 'uploading').length);
const limitReached = computed(() => props.maxCount !== null && props.modelValue.length + uploadingCount.value >= props.maxCount);
const acceptAttr = computed(() => (props.accept && props.accept.length > 0 ? props.accept.join(',') : 'image/*,application/pdf'));

watch(uploading, (value) => emit('update:busy', value), { immediate: true });

function openFilePicker(): void {
    cameraHint.value = '';
    fileInput.value?.click();
}

function openCapture(): void {
    cameraHint.value = '';
    if (!isSecureCameraContext()) {
        cameraHint.value = t('Not in a secure HTTPS context; the browser may restrict camera access. Use HTTPS or choose a photo from the gallery.');
    }
    captureInput.value?.click();
}

function updateValue(next: number[]): void {
    emit('update:modelValue', next);
}

async function runTask(task: UploadTask): Promise<void> {
    task.status = 'uploading';
    task.error = undefined;
    task.percent = 0;
    try {
        let file = task.file;
        if (file.type.startsWith('image/')) {
            file = await compressImage(file);
            if (file !== task.file) {
                task.file = file;
                task.name = file.name;
            }
        }
        const attachment = await uploadAttachment(
            file,
            { businessType: props.businessType, businessId: Math.max(0, props.businessId), fieldCode: props.fieldCode || undefined },
            (percent) => {
                task.percent = percent;
            },
        );
        tasks.value = tasks.value.filter((item) => item.key !== task.key);
        if (!ownedIds.value.includes(attachment.id) && !props.modelValue.includes(attachment.id)) {
            if (props.multiple) {
                ownedIds.value = [...ownedIds.value, attachment.id];
                updateValue([...props.modelValue, attachment.id]);
            } else {
                ownedIds.value = [attachment.id];
                updateValue([attachment.id]);
            }
        }
    } catch (error) {
        task.status = 'error';
        task.error = errorMessage(error);
    }
}

function handleFiles(files: FileList | null): void {
    if (!files || files.length === 0) return;
    if (!props.businessType) {
        emit('error', t('Business type is missing; cannot upload attachments'));
        return;
    }
    let list = Array.from(files);
    if (!props.multiple) list = list.slice(0, 1);
    if (props.maxCount !== null) {
        const remaining = props.maxCount - props.modelValue.length - uploadingCount.value;
        if (remaining <= 0) {
            emit('error', t('Upload at most {0} attachments', [props.maxCount]));
            return;
        }
        list = list.slice(0, remaining);
    }
    for (const file of list) {
        const task: UploadTask = reactive({
            key: newId('up'),
            name: file.name || 'photo.jpg',
            percent: 0,
            status: 'uploading',
            file,
        });
        tasks.value = [...tasks.value, task];
        void runTask(task);
    }
}

function onInputChange(event: Event): void {
    const input = event.target as HTMLInputElement;
    handleFiles(input.files);
    input.value = '';
}

function retryTask(task: UploadTask): void {
    void runTask(task);
}

function removeTask(key: string): void {
    tasks.value = tasks.value.filter((task) => task.key !== key);
}

function removeAttachment(id: number): void {
    confirmRemoveId.value = null;
    updateValue(props.modelValue.filter((item) => item !== id));
    if (ownedIds.value.includes(id)) {
        ownedIds.value = ownedIds.value.filter((item) => item !== id);
        void deleteAttachment(id).catch(() => {
            // The attachment stays on the server if cleanup fails; removing the reference is enough here.
        });
    }
}

async function download(id: number): Promise<void> {
    if (downloadingId.value !== null) return;
    downloadingId.value = id;
    try {
        await downloadAttachment(id, `attachment-${id}`);
    } catch (error) {
        emit('error', errorMessage(error));
    } finally {
        downloadingId.value = null;
    }
}
</script>

<template>
    <div class="form-group">
        <div class="row row-wrap">
            <button
                v-if="camera"
                type="button"
                class="btn btn-secondary btn-sm"
                :disabled="disabled || uploading || limitReached"
                @click="openCapture"
            >
                {{ t('Take Photo') }}
            </button>
            <button
                type="button"
                class="btn btn-secondary btn-sm"
                :disabled="disabled || uploading || limitReached"
                @click="openFilePicker"
            >
                {{ t('Choose File') }}
            </button>
            <span v-if="uploading" class="muted small" role="status">{{ t('Uploading…') }}</span>
            <span v-else-if="maxCount" class="muted small">{{ t('Max') }} {{ maxCount }} {{ t('items') }}</span>
        </div>
        <input
            ref="fileInput"
            class="sr-only"
            type="file"
            :accept="acceptAttr"
            :multiple="multiple"
            :disabled="disabled"
            tabindex="-1"
            aria-hidden="true"
            @change="onInputChange"
        />
        <input
            ref="captureInput"
            class="sr-only"
            type="file"
            accept="image/*"
            capture="environment"
            :disabled="disabled"
            tabindex="-1"
            aria-hidden="true"
            @change="onInputChange"
        />
        <p v-if="cameraHint" class="banner banner-warning" role="status" style="margin-top: 8px; margin-bottom: 0">{{ cameraHint }}</p>
        <p v-if="!businessType" class="field-help">{{ t('Business type is not provided; attachment upload is unavailable') }}</p>

        <div v-if="modelValue.length > 0 || tasks.length > 0" class="attach-list">
            <div v-for="id in modelValue" :key="`att-${id}`" class="attach-item">
                <span class="name">{{ t('Attachment #') }}{{ id }}</span>
                <button type="button" class="link-btn" :disabled="downloadingId === id" @click="download(id)">
                    {{ downloadingId === id ? t('Downloading…') : t('Download') }}
                </button>
                <template v-if="!disabled && confirmRemoveId === id">
                    <button
                        type="button"
                        class="link-btn"
                        style="color: var(--h5-danger)"
                        :aria-label="t('Confirm remove attachment {0}', [id])"
                        @click="removeAttachment(id)"
                    >
                        {{ t('Confirm Remove') }}
                    </button>
                    <button type="button" class="link-btn" @click="confirmRemoveId = null">{{ t('Cancel') }}</button>
                </template>
                <button
                    v-else-if="!disabled"
                    type="button"
                    class="link-btn"
                    style="color: var(--h5-danger)"
                    :aria-label="t('Remove attachment {0}', [id])"
                    @click="confirmRemoveId = id"
                >
                    {{ t('Remove') }}
                </button>
            </div>
            <div v-for="task in tasks" :key="task.key" class="attach-item" style="flex-direction: column; align-items: stretch; gap: 4px">
                <div class="row-between">
                    <span class="name">{{ task.name }}</span>
                    <span v-if="task.status === 'uploading'" class="muted small">{{ Math.round(task.percent) }}%</span>
                    <template v-else>
                        <span class="row">
                            <button type="button" class="link-btn" @click="retryTask(task)">{{ t('Retry') }}</button>
                            <button type="button" class="link-btn" style="color: var(--h5-danger)" @click="removeTask(task.key)">{{ t('Remove') }}</button>
                        </span>
                    </template>
                </div>
                <div v-if="task.status === 'uploading'" class="progress" role="progressbar" :aria-valuenow="Math.round(task.percent)" aria-valuemin="0" aria-valuemax="100">
                    <span :style="{ width: `${Math.max(4, Math.min(100, task.percent))}%` }"></span>
                </div>
                <p v-else class="field-error" role="alert">{{ task.error }}</p>
            </div>
        </div>
    </div>
</template>
