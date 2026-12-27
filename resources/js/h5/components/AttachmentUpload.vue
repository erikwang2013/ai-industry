<script setup lang="ts">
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
        cameraHint.value = '当前不是 HTTPS 安全环境，浏览器可能限制调用摄像头。建议使用 HTTPS 访问，或直接从相册选择照片。';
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
            ownedIds.value = [...ownedIds.value, attachment.id];
            updateValue([...props.modelValue, attachment.id]);
        }
    } catch (error) {
        task.status = 'error';
        task.error = errorMessage(error);
    }
}

function handleFiles(files: FileList | null): void {
    if (!files || files.length === 0) return;
    if (!props.businessType) {
        emit('error', '缺少业务类型，无法上传附件');
        return;
    }
    let list = Array.from(files);
    if (!props.multiple) list = list.slice(0, 1);
    if (props.maxCount !== null) {
        const remaining = props.maxCount - props.modelValue.length - uploadingCount.value;
        if (remaining <= 0) {
            emit('error', `最多上传 ${props.maxCount} 个附件`);
            return;
        }
        list = list.slice(0, remaining);
    }
    for (const file of list) {
        if (props.maxCount === null && !props.multiple) break;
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
                拍照上传
            </button>
            <button
                type="button"
                class="btn btn-secondary btn-sm"
                :disabled="disabled || uploading || limitReached"
                @click="openFilePicker"
            >
                选择文件
            </button>
            <span v-if="uploading" class="muted small" role="status">正在上传…</span>
            <span v-else-if="maxCount" class="muted small">最多 {{ maxCount }} 个</span>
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
        <p v-if="!businessType" class="field-help">未提供业务类型，附件上传暂不可用</p>

        <div v-if="modelValue.length > 0 || tasks.length > 0" class="attach-list">
            <div v-for="id in modelValue" :key="`att-${id}`" class="attach-item">
                <span class="name">附件 #{{ id }}</span>
                <button type="button" class="link-btn" :disabled="downloadingId === id" @click="download(id)">
                    {{ downloadingId === id ? '下载中…' : '下载' }}
                </button>
                <button
                    v-if="!disabled"
                    type="button"
                    class="link-btn"
                    style="color: var(--h5-danger)"
                    :aria-label="`移除附件 ${id}`"
                    @click="removeAttachment(id)"
                >
                    移除
                </button>
            </div>
            <div v-for="task in tasks" :key="task.key" class="attach-item" style="flex-direction: column; align-items: stretch; gap: 4px">
                <div class="row-between">
                    <span class="name">{{ task.name }}</span>
                    <span v-if="task.status === 'uploading'" class="muted small">{{ Math.round(task.percent) }}%</span>
                    <template v-else>
                        <span class="row">
                            <button type="button" class="link-btn" @click="retryTask(task)">重试</button>
                            <button type="button" class="link-btn" style="color: var(--h5-danger)" @click="removeTask(task.key)">移除</button>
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
