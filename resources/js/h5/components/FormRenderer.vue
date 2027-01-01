<script setup lang="ts">
import { t } from '../lib/i18n';
import { computed, reactive, watch } from 'vue';
import FormField from './FormField.vue';
import { isFieldVisible, type FormField as FormFieldSchema, type FormSchema } from '../lib/form';

const props = withDefaults(defineProps<{
    schema: FormSchema;
    modelValue: Record<string, unknown>;
    errors?: Record<string, string[]>;
    disabled?: boolean;
    submitting?: boolean;
    businessType?: string;
    activeAction?: string;
    showActions?: boolean;
}>(), {
    errors: () => ({}),
    disabled: false,
    submitting: false,
    businessType: '',
    activeAction: '',
    showActions: true,
});

const emit = defineEmits<{
    'update:modelValue': [value: Record<string, unknown>];
    submit: [action: string];
    'blur-field': [key: string];
    'update:uploading': [value: boolean];
    error: [message: string];
}>();

const uploadingMap = reactive<Record<string, boolean>>({});
const hasUploading = computed(() => Object.values(uploadingMap).some(Boolean));

watch(hasUploading, (value) => emit('update:uploading', value), { immediate: true });

const visibleSections = computed(() => props.schema.sections
    .map((section) => ({
        ...section,
        fields: section.fields
            .map((key) => props.schema.fields[key])
            .filter((field): field is FormFieldSchema => Boolean(field) && isFieldVisible(field, props.modelValue)),
    }))
    .filter((section) => section.fields.length > 0));

function fieldError(key: string): string {
    return props.errors[key]?.[0] ?? '';
}

function setField(key: string, value: unknown): void {
    emit('update:modelValue', { ...props.modelValue, [key]: value });
}

function setUploading(key: string, value: boolean): void {
    if (value) uploadingMap[key] = true;
    else delete uploadingMap[key];
}

function focusField(key: string): void {
    if (typeof document === 'undefined') return;
    const container = document.querySelector(`[data-field-key="${key}"]`);
    if (!container) return;
    if (typeof container.scrollIntoView === 'function') {
        container.scrollIntoView({ block: 'center', behavior: 'smooth' });
    }
    const target = container.querySelector<HTMLElement>('input:not([type="hidden"]), select, textarea, button');
    target?.focus({ preventScroll: true });
}

function focusFirstError(errors: Record<string, string[]>): boolean {
    const key = props.schema.fieldOrder.find((fieldKey) => (errors[fieldKey]?.length ?? 0) > 0)
        ?? Object.keys(errors).find((fieldKey) => (errors[fieldKey]?.length ?? 0) > 0);
    if (!key) return false;
    focusField(key);
    return true;
}

defineExpose({ focusFirstError, focusField, hasUploading });
</script>

<template>
    <form class="form-renderer" novalidate @submit.prevent>
        <div v-if="visibleSections.length === 0" class="state">{{ t('This form has no editable fields') }}</div>

        <section
            v-for="section in visibleSections"
            :key="section.key"
            class="form-section"
            :aria-labelledby="`sec-${section.key}`"
        >
            <h2 :id="`sec-${section.key}`">{{ section.title }}</h2>
            <p v-if="section.description" class="form-section-desc">{{ section.description }}</p>
            <FormField
                v-for="field in section.fields"
                :key="field.key"
                :field="field"
                :model-value="modelValue[field.key]"
                :error="fieldError(field.key)"
                :disabled="disabled"
                :business-type="businessType"
                :record-id="schema.recordId"
                @update:model-value="setField(field.key, $event)"
                @blur="emit('blur-field', field.key)"
                @update:uploading="setUploading(field.key, $event)"
                @error="emit('error', $event)"
            />
        </section>

        <div v-if="showActions" class="sticky-actions">
            <button
                v-for="(action, index) in schema.actions"
                :key="action.code"
                type="button"
                class="btn"
                :class="index === 0 ? 'btn-primary' : 'btn-secondary'"
                :disabled="disabled || submitting || hasUploading"
                @click="emit('submit', action.code)"
            >
                <span v-if="submitting && activeAction === action.code" class="spinner spinner-sm" aria-hidden="true"></span>
                {{ submitting && activeAction === action.code ? t('Submitting…') : action.label }}
            </button>
        </div>
        <p v-if="hasUploading" class="muted small" role="status" style="text-align: center; margin-top: 8px">{{ t('Attachment uploading; you can submit when done') }}</p>
    </form>
</template>
