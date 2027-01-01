<script setup lang="ts">
import { t } from '../lib/i18n';
withDefaults(defineProps<{
    loading?: boolean;
    error?: string | null;
    empty?: boolean;
    emptyText?: string;
    loadingText?: string;
    retryText?: string;
}>(), {
    loading: false,
    error: null,
    empty: false,
    emptyText: t('No data'),
    loadingText: t('Loading…'),
    retryText: t('Retry'),
});

defineEmits<{ retry: [] }>();
</script>

<template>
    <div v-if="loading" class="state" role="status" aria-live="polite">
        <span class="spinner" aria-hidden="true"></span>
        <p>{{ loadingText }}</p>
    </div>
    <div v-else-if="error" class="state state-error" role="alert">
        <p>{{ error }}</p>
        <button type="button" class="btn btn-secondary btn-sm" @click="$emit('retry')">{{ retryText }}</button>
    </div>
    <div v-else-if="empty" class="state state-empty">
        <p>{{ emptyText }}</p>
        <slot name="empty" />
    </div>
    <slot v-else />
</template>
