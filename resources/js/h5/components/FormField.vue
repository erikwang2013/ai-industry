<script setup lang="ts">
import { t } from '../lib/i18n';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AttachmentUpload from './AttachmentUpload.vue';
import { getDictionary, lookupEntity, lookupOne, type LookupOption } from '../lib/business';
import { normalizeAttachmentValue, type FormField } from '../lib/form';
import { errorMessage } from '../lib/util';

const props = withDefaults(defineProps<{
    field: FormField;
    modelValue: unknown;
    error?: string;
    disabled?: boolean;
    businessType?: string;
    recordId?: number | null;
    uploading?: boolean;
}>(), {
    error: '',
    disabled: false,
    businessType: '',
    recordId: null,
    uploading: false,
});

const emit = defineEmits<{
    'update:modelValue': [value: unknown];
    blur: [];
    'update:uploading': [value: boolean];
    error: [message: string];
}>();

const inputId = computed(() => `field-${props.field.key}`);
const helpId = computed(() => `${inputId.value}-help`);
const errorId = computed(() => `${inputId.value}-error`);

const isComputed = computed(() => props.field.type === 'computed' || props.field.component === 'computed' || props.field.system);
const isReadonlyDisplay = computed(() => isComputed.value || props.field.readonly || props.field.component === 'readonly');
const isDisabled = computed(() => props.disabled || isReadonlyDisplay.value);
const isSwitch = computed(() => props.field.type === 'boolean' || props.field.component === 'switch');
const isAttachment = computed(() => props.field.type === 'attachment' || props.field.component === 'upload');
const isTextarea = computed(() => props.field.type === 'text' || props.field.component === 'textarea');
const isSelect = computed(() => ['select', 'dictionary_select', 'enum_select'].includes(props.field.component) || props.field.type === 'enum');
const isRemote = computed(() => props.field.component === 'remote_select' || props.field.component === 'user_select' || props.field.component === 'reference_select');
const isLookup = computed(() => (props.field.type === 'reference' || isRemote.value) && lookupEntityName.value !== '');
const lookupEntityName = computed(() => props.field.ref || props.field.scope || '');
const isNumericReference = computed(() => (props.field.type === 'reference' || isRemote.value) && lookupEntityName.value === '');
const isNumber = computed(() => ['number', 'integer', 'decimal'].includes(props.field.component) || ['integer', 'bigint', 'decimal'].includes(props.field.type));
const isDate = computed(() => props.field.type === 'date' || props.field.component === 'date_picker');
const isDateTime = computed(() => props.field.type === 'datetime' || props.field.component === 'datetime_picker');
const isJson = computed(() => props.field.type === 'json' || props.field.component === 'json_editor');

const textValue = computed(() => (props.modelValue === null || props.modelValue === undefined ? '' : String(props.modelValue)));
const boolValue = computed(() => props.modelValue === true || props.modelValue === 1 || props.modelValue === '1' || props.modelValue === 'true');
const datetimeInputValue = computed(() => {
    const normalized = textValue.value.replace(' ', 'T');
    return normalized.length === 16 ? normalized : normalized.slice(0, 19);
});
const describedBy = computed(() => {
    const ids: string[] = [];
    if (props.field.help) ids.push(helpId.value);
    if (props.error) ids.push(errorId.value);
    return ids.length > 0 ? ids.join(' ') : undefined;
});

function update(value: unknown): void {
    emit('update:modelValue', value);
}

/* ------------------------------- select options ---------------------------- */

const dictOptions = ref<{ code: string; label: string }[]>([]);
const dictLoading = ref(false);
const dictError = ref('');

async function loadDictionary(): Promise<void> {
    const name = props.field.dictionary;
    if (!name) return;
    dictLoading.value = true;
    dictError.value = '';
    try {
        dictOptions.value = await getDictionary(name);
    } catch (error) {
        dictError.value = errorMessage(error);
    } finally {
        dictLoading.value = false;
    }
}

const selectOptions = computed<{ code: string; label: string; disabled?: boolean }[]>(() => {
    if (props.field.options.length > 0) return props.field.options;
    if (dictOptions.value.length > 0) return dictOptions.value;
    if (props.field.values && props.field.values.length > 0) {
        return props.field.values.map((code) => ({ code, label: code }));
    }
    return [];
});

const selectOptionsWithCurrent = computed(() => {
    const list = [...selectOptions.value];
    if (textValue.value !== '' && !list.some((option) => option.code === textValue.value)) {
        list.unshift({ code: textValue.value, label: textValue.value });
    }
    return list;
});

/* ---------------------------------- lookup --------------------------------- */

const lookupKeyword = ref('');
const lookupResults = ref<LookupOption[]>([]);
const lookupLoading = ref(false);
const lookupError = ref('');
const lookupSearched = ref(false);
const selectedLabel = ref('');
const resolvedId = ref<number | null>(null);
const manualMode = ref(false);
let lookupTimer: number | null = null;
let lookupSeq = 0;

function clearLookupTimer(): void {
    if (lookupTimer !== null && typeof window !== 'undefined') {
        window.clearTimeout(lookupTimer);
        lookupTimer = null;
    }
}

async function resolveSelectedLabel(id: number): Promise<void> {
    if (!lookupEntityName.value) return;
    const seq = ++lookupSeq;
    try {
        const option = await lookupOne(lookupEntityName.value, id);
        if (seq === lookupSeq) {
            selectedLabel.value = option ? option.label : `#${id}`;
            resolvedId.value = id;
        }
    } catch {
        if (seq === lookupSeq) {
            selectedLabel.value = `#${id}`;
            resolvedId.value = id;
        }
    }
}

async function runLookup(): Promise<void> {
    const keyword = lookupKeyword.value.trim();
    if (keyword === '') {
        lookupResults.value = [];
        lookupSearched.value = false;
        lookupError.value = '';
        return;
    }
    const seq = ++lookupSeq;
    lookupLoading.value = true;
    lookupError.value = '';
    try {
        const page = await lookupEntity(lookupEntityName.value, keyword, 1, 15);
        if (seq !== lookupSeq) return;
        lookupResults.value = page.items;
        lookupSearched.value = true;
    } catch (error) {
        if (seq !== lookupSeq) return;
        lookupError.value = errorMessage(error);
        lookupResults.value = [];
    } finally {
        if (seq === lookupSeq) lookupLoading.value = false;
    }
}

function onLookupInput(event: Event): void {
    lookupKeyword.value = (event.target as HTMLInputElement).value;
    clearLookupTimer();
    lookupTimer = window.setTimeout(() => {
        void runLookup();
    }, 300);
}

function applyLookup(option: LookupOption): void {
    lookupSeq += 1;
    selectedLabel.value = option.label;
    resolvedId.value = option.id;
    lookupKeyword.value = '';
    lookupResults.value = [];
    lookupSearched.value = false;
    lookupError.value = '';
    update(option.id);
}

function clearLookup(): void {
    lookupSeq += 1;
    selectedLabel.value = '';
    resolvedId.value = null;
    lookupKeyword.value = '';
    lookupResults.value = [];
    lookupSearched.value = false;
    update(null);
}

/* ----------------------------------- json ---------------------------------- */

const jsonText = ref('');
const jsonError = ref('');

function onJsonInput(event: Event): void {
    const raw = (event.target as HTMLTextAreaElement).value;
    jsonText.value = raw;
    if (raw.trim() === '') {
        jsonError.value = '';
        update(null);
        return;
    }
    try {
        const parsed = JSON.parse(raw);
        jsonError.value = '';
        update(parsed);
    } catch {
        jsonError.value = t('Invalid JSON format; check brackets and quotes');
        update(raw);
    }
}

/* --------------------------------- display --------------------------------- */

function formatScalar(value: unknown): string {
    if (value === null || value === undefined || value === '') return '—';
    if (typeof value === 'boolean') return value ? t('Yes') : t('No');
    if (Array.isArray(value)) {
        if (value.length === 0) return '—';
        return value.map((item) => formatScalar(item)).join(', ');
    }
    if (typeof value === 'object') return JSON.stringify(value);
    const text = String(value);
    const option = selectOptions.value.find((item) => item.code === text);
    if (option) return option.label;
    return text;
}

const displayValue = computed(() => {
    if (isAttachment.value) {
        const ids = normalizeAttachmentValue(props.modelValue);
        return ids.length > 0 ? ids.map((id) => t('Attachment #{0}', [id])).join(', ') : '—';
    }
    if (isSelect.value) return formatScalar(props.modelValue);
    return formatScalar(props.modelValue);
});

const displayError = computed(() => (isJson.value && jsonError.value ? jsonError.value : props.error));

const attachmentIds = computed(() => normalizeAttachmentValue(props.modelValue));
function onAttachmentUpdate(ids: number[]): void {
    update(ids);
}

/* --------------------------------- lifecycle ------------------------------- */

onMounted(() => {
    if ((isSelect.value || props.field.dictionary) && props.field.options.length === 0 && props.field.dictionary && dictOptions.value.length === 0) {
        void loadDictionary();
    }
    if (isLookup.value || isNumericReference.value) {
        const current = Number(props.modelValue);
        if (Number.isFinite(current) && current > 0 && resolvedId.value !== current) {
            if (lookupEntityName.value) void resolveSelectedLabel(current);
            else {
                selectedLabel.value = `#${current}`;
                resolvedId.value = current;
            }
        }
    }
    if (isJson.value) {
        if (props.modelValue !== null && props.modelValue !== undefined && typeof props.modelValue === 'object') {
            jsonText.value = JSON.stringify(props.modelValue, null, 2);
        } else if (typeof props.modelValue === 'string') {
            jsonText.value = props.modelValue;
        }
    }
});

onBeforeUnmount(clearLookupTimer);

watch(() => props.modelValue, (value) => {
    if (isLookup.value || isNumericReference.value) {
        const id = Number(value);
        if (!Number.isFinite(id) || id <= 0) {
            selectedLabel.value = '';
            resolvedId.value = null;
        } else if (resolvedId.value !== id) {
            if (lookupEntityName.value) void resolveSelectedLabel(id);
            else {
                selectedLabel.value = `#${id}`;
                resolvedId.value = id;
            }
        }
    }
});
</script>

<template>
    <div class="form-group" :data-field-key="field.key">
        <!-- read-only / computed -->
        <template v-if="isReadonlyDisplay">
            <span class="form-label">{{ field.label }}</span>
            <div class="readonly-value">{{ displayValue }}</div>
            <p v-if="field.help" class="field-help">{{ field.help }}</p>
        </template>

        <!-- switch -->
        <template v-else-if="isSwitch">
            <label class="switch">
                <input
                    :id="inputId"
                    type="checkbox"
                    role="switch"
                    :checked="boolValue"
                    :disabled="isDisabled"
                    :aria-describedby="describedBy"
                    @change="update(($event.target as HTMLInputElement).checked)"
                    @blur="emit('blur')"
                />
                <span class="switch-track" aria-hidden="true"></span>
                <span>
                    {{ field.label }}
                    <span v-if="field.required" class="required" aria-hidden="true">*</span>
                </span>
            </label>
            <p v-if="field.help" :id="helpId" class="field-help">{{ field.help }}</p>
            <p v-if="error" :id="errorId" class="field-error" role="alert">{{ error }}</p>
        </template>

        <!-- attachment -->
        <template v-else-if="isAttachment">
            <span class="form-label">
                {{ field.label }}
                <span v-if="field.required" class="required" aria-hidden="true">*</span>
            </span>
            <AttachmentUpload
                :model-value="attachmentIds"
                :business-type="businessType"
                :business-id="recordId ?? 0"
                :field-code="field.key"
                :accept="field.accept"
                :multiple="field.multiple"
                :max-count="field.max_count"
                :disabled="isDisabled"
                @update:model-value="onAttachmentUpdate"
                @update:busy="emit('update:uploading', $event)"
                @error="emit('error', $event)"
            />
            <p v-if="field.help" class="field-help">{{ field.help }}</p>
            <p v-if="error" :id="errorId" class="field-error" role="alert">{{ error }}</p>
        </template>

        <!-- remote lookup -->
        <template v-else-if="isLookup">
            <label class="form-label" :for="inputId">
                {{ field.label }}
                <span v-if="field.required" class="required" aria-hidden="true">*</span>
            </label>
            <div v-if="modelValue !== null && modelValue !== undefined && modelValue !== ''" class="row row-wrap" style="margin-bottom: 6px">
                <span class="selected-chip">
                    {{ selectedLabel || t('Selected') }}(#{{ modelValue }})
                    <button v-if="!isDisabled" type="button" :aria-label="t('Clear Selection')" @click="clearLookup">×</button>
                </span>
                <button v-if="!isDisabled" type="button" class="link-btn" @click="clearLookup">{{ t('Select Again') }}</button>
            </div>
            <template v-if="!manualMode">
                <div class="input-with-btn">
                    <input
                        :id="inputId"
                        class="input"
                        :class="{ 'has-error': Boolean(error) }"
                        type="search"
                        :value="lookupKeyword"
                        :placeholder="field.placeholder || t('Enter keywords to search {0}', [field.label])"
                        :disabled="isDisabled"
                        :aria-describedby="describedBy"
                        :aria-invalid="error ? 'true' : undefined"
                        autocomplete="off"
                        @input="onLookupInput"
                        @keydown.enter.prevent="runLookup"
                    />
                    <button type="button" class="btn btn-secondary btn-sm" :disabled="isDisabled || lookupLoading" @click="runLookup">{{ t('Search') }}</button>
                </div>
                <p v-if="lookupLoading" class="field-help" role="status">{{ t('Searching…') }}</p>
                <p v-else-if="lookupError" class="field-error" role="alert">
                    {{ lookupError }}
                    <button type="button" class="link-btn" @click="runLookup">{{ t('Retry') }}</button>
                </p>
                <div v-else-if="lookupResults.length > 0" class="lookup-results" role="listbox" :aria-label="t('{0} candidates', [field.label])">
                    <button
                        v-for="option in lookupResults"
                        :key="option.id"
                        type="button"
                        class="lookup-option"
                        role="option"
                        @click="applyLookup(option)"
                    >
                        <span>{{ option.label }}</span>
                        <span v-if="option.sublabel" class="muted small">{{ option.sublabel }}</span>
                    </button>
                </div>
                <p v-else-if="lookupSearched && lookupKeyword.trim() !== ''" class="field-help">{{ t('No matching record found; adjust the keyword or enter the code directly') }}</p>
                <button type="button" class="link-btn" :disabled="isDisabled" @click="manualMode = true">{{ t('Enter Code Directly') }}</button>
            </template>
            <template v-else>
                <div class="input-with-btn">
                    <input
                        :id="inputId"
                        class="input"
                        :class="{ 'has-error': Boolean(error) }"
                        type="number"
                        inputmode="numeric"
                        min="1"
                        step="1"
                        :value="textValue"
                        :placeholder="t('Please enter {0} code', [field.label])"
                        :disabled="isDisabled"
                        :aria-describedby="describedBy"
                        :aria-invalid="error ? 'true' : undefined"
                        @input="update(($event.target as HTMLInputElement).value)"
                        @blur="emit('blur')"
                    />
                    <button type="button" class="btn btn-secondary btn-sm" :disabled="isDisabled" @click="manualMode = false">{{ t('Switch to Search') }}</button>
                </div>
            </template>
            <p v-if="field.help" :id="helpId" class="field-help">{{ field.help }}</p>
            <p v-if="error" :id="errorId" class="field-error" role="alert">{{ error }}</p>
        </template>

        <!-- numeric reference without lookup entity -->
        <template v-else-if="isNumericReference">
            <label class="form-label" :for="inputId">
                {{ field.label }}
                <span v-if="field.required" class="required" aria-hidden="true">*</span>
            </label>
            <input
                :id="inputId"
                class="input"
                :class="{ 'has-error': Boolean(error) }"
                type="number"
                inputmode="numeric"
                min="1"
                step="1"
                :value="textValue"
                :placeholder="field.placeholder || t('Please enter {0} code', [field.label])"
                :disabled="isDisabled"
                :aria-describedby="describedBy"
                :aria-invalid="error ? 'true' : undefined"
                @input="update(($event.target as HTMLInputElement).value)"
                @blur="emit('blur')"
            />
            <p v-if="field.help" :id="helpId" class="field-help">{{ field.help }}</p>
            <p v-if="error" :id="errorId" class="field-error" role="alert">{{ error }}</p>
        </template>

        <!-- select / dictionary / enum -->
        <template v-else-if="isSelect">
            <label class="form-label" :for="inputId">
                {{ field.label }}
                <span v-if="field.required" class="required" aria-hidden="true">*</span>
            </label>
            <select
                :id="inputId"
                class="select"
                :class="{ 'has-error': Boolean(error) }"
                :value="textValue"
                :disabled="isDisabled || dictLoading"
                :aria-describedby="describedBy"
                :aria-invalid="error ? 'true' : undefined"
                @change="update(($event.target as HTMLSelectElement).value)"
                @blur="emit('blur')"
            >
                <option value="">{{ dictLoading ? t('Loading options…') : t('Please select') }}</option>
                <option v-for="option in selectOptionsWithCurrent" :key="option.code" :value="option.code" :disabled="option.disabled">
                    {{ option.label }}
                </option>
            </select>
            <p v-if="dictError" class="field-error" role="alert">
                {{ t('Failed to load options: ') }}{{ dictError }}
                <button type="button" class="link-btn" @click="loadDictionary">{{ t('Retry') }}</button>
            </p>
            <p v-if="field.help" :id="helpId" class="field-help">{{ field.help }}</p>
            <p v-if="error" :id="errorId" class="field-error" role="alert">{{ error }}</p>
        </template>

        <!-- textarea -->
        <template v-else-if="isTextarea">
            <label class="form-label" :for="inputId">
                {{ field.label }}
                <span v-if="field.required" class="required" aria-hidden="true">*</span>
            </label>
            <textarea
                :id="inputId"
                class="textarea"
                :class="{ 'has-error': Boolean(error) }"
                :value="textValue"
                :placeholder="field.placeholder"
                :maxlength="field.length ?? undefined"
                :disabled="isDisabled"
                :aria-describedby="describedBy"
                :aria-invalid="error ? 'true' : undefined"
                rows="3"
                @input="update(($event.target as HTMLTextAreaElement).value)"
                @blur="emit('blur')"
            ></textarea>
            <p v-if="field.help" :id="helpId" class="field-help">{{ field.help }}</p>
            <p v-if="error" :id="errorId" class="field-error" role="alert">{{ error }}</p>
        </template>

        <!-- json -->
        <template v-else-if="isJson">
            <label class="form-label" :for="inputId">
                {{ field.label }}
                <span v-if="field.required" class="required" aria-hidden="true">*</span>
            </label>
            <textarea
                :id="inputId"
                class="textarea"
                :class="{ 'has-error': Boolean(displayError) }"
                :value="jsonText"
                :placeholder="field.placeholder || t('Please enter JSON')"
                :disabled="isDisabled"
                :aria-describedby="describedBy"
                :aria-invalid="displayError ? 'true' : undefined"
                rows="4"
                spellcheck="false"
                @input="onJsonInput"
                @blur="emit('blur')"
            ></textarea>
            <p v-if="field.help" :id="helpId" class="field-help">{{ field.help }}</p>
            <p v-if="displayError" :id="errorId" class="field-error" role="alert">{{ displayError }}</p>
        </template>

        <!-- date / datetime -->
        <template v-else-if="isDate || isDateTime">
            <label class="form-label" :for="inputId">
                {{ field.label }}
                <span v-if="field.required" class="required" aria-hidden="true">*</span>
            </label>
            <input
                :id="inputId"
                class="input"
                :class="{ 'has-error': Boolean(error) }"
                :type="isDate ? 'date' : 'datetime-local'"
                :step="isDateTime ? 1 : undefined"
                :value="isDate ? textValue : datetimeInputValue"
                :disabled="isDisabled"
                :aria-describedby="describedBy"
                :aria-invalid="error ? 'true' : undefined"
                @input="update(($event.target as HTMLInputElement).value)"
                @blur="emit('blur')"
            />
            <p v-if="field.help" :id="helpId" class="field-help">{{ field.help }}</p>
            <p v-if="error" :id="errorId" class="field-error" role="alert">{{ error }}</p>
        </template>

        <!-- number -->
        <template v-else-if="isNumber">
            <label class="form-label" :for="inputId">
                {{ field.label }}
                <span v-if="field.required" class="required" aria-hidden="true">*</span>
                <span v-if="field.unit" class="muted small">({{ field.unit }})</span>
            </label>
            <input
                :id="inputId"
                class="input"
                :class="{ 'has-error': Boolean(error) }"
                type="number"
                :inputmode="field.type === 'decimal' ? 'decimal' : 'numeric'"
                :step="field.type === 'decimal' ? 'any' : '1'"
                :min="field.min ?? undefined"
                :max="field.max ?? undefined"
                :value="textValue"
                :placeholder="field.placeholder"
                :disabled="isDisabled"
                :aria-describedby="describedBy"
                :aria-invalid="error ? 'true' : undefined"
                @input="update(($event.target as HTMLInputElement).value)"
                @blur="emit('blur')"
            />
            <p v-if="field.help" :id="helpId" class="field-help">{{ field.help }}</p>
            <p v-if="error" :id="errorId" class="field-error" role="alert">{{ error }}</p>
        </template>

        <!-- default text -->
        <template v-else>
            <label class="form-label" :for="inputId">
                {{ field.label }}
                <span v-if="field.required" class="required" aria-hidden="true">*</span>
            </label>
            <input
                :id="inputId"
                class="input"
                :class="{ 'has-error': Boolean(error) }"
                type="text"
                :value="textValue"
                :placeholder="field.placeholder"
                :maxlength="field.length ?? undefined"
                :disabled="isDisabled"
                :aria-describedby="describedBy"
                :aria-invalid="error ? 'true' : undefined"
                autocomplete="off"
                @input="update(($event.target as HTMLInputElement).value)"
                @blur="emit('blur')"
            />
            <p v-if="field.help" :id="helpId" class="field-help">{{ field.help }}</p>
            <p v-if="error" :id="errorId" class="field-error" role="alert">{{ error }}</p>
        </template>
    </div>
</template>
