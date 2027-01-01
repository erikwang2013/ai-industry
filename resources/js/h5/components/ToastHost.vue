<script setup lang="ts">
import { t } from '../lib/i18n';
import { dismissToast, toastState } from '../lib/toast';
</script>

<template>
    <div class="toast-host" aria-live="polite">
        <div
            v-for="item in toastState.items"
            :key="item.id"
            class="toast"
            :class="`toast-${item.type}`"
            :role="item.type === 'error' ? 'alert' : 'status'"
        >
            <p>{{ item.message }}</p>
            <button type="button" :aria-label="t('Dismiss message')" @click="dismissToast(item.id)">×</button>
        </div>
    </div>
</template>
