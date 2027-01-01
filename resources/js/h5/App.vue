<script setup lang="ts">
import { t } from './lib/i18n';
import { computed, onErrorCaptured, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AppShell from './components/AppShell.vue';
import ToastHost from './components/ToastHost.vue';

const route = useRoute();
const bare = computed(() => route.meta.bare === true);
const crashed = ref(false);

onErrorCaptured((error) => {
    crashed.value = true;
    if (import.meta.env.DEV) console.error(error);
    return false;
});

watch(() => route.fullPath, () => {
    crashed.value = false;
});

function reload(): void {
    if (typeof window !== 'undefined') window.location.reload();
}
</script>

<template>
    <div v-if="crashed" class="state" role="alert">
        <p class="page-title" style="margin: 0">{{ t('Page Error') }}</p>
        <p>{{ t('Refresh the page and try again; contact your administrator if the problem persists.') }}</p>
        <div class="btn-row" style="justify-content: center; margin-top: 6px">
            <button type="button" class="btn btn-primary" @click="reload">{{ t('Refresh Page') }}</button>
            <RouterLink to="/todos" class="btn btn-secondary">{{ t('Back to Todos') }}</RouterLink>
        </div>
    </div>
    <RouterView v-else-if="bare" />
    <AppShell v-else>
        <RouterView />
    </AppShell>
    <ToastHost />
</template>
