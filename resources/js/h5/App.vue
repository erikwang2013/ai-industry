<script setup lang="ts">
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
        <p class="page-title" style="margin: 0">页面出现异常</p>
        <p>请刷新页面重试；如问题持续，请联系管理员。</p>
        <div class="btn-row" style="justify-content: center; margin-top: 6px">
            <button type="button" class="btn btn-primary" @click="reload">刷新页面</button>
            <RouterLink to="/todos" class="btn btn-secondary">回到待办</RouterLink>
        </div>
    </div>
    <RouterView v-else-if="bare" />
    <AppShell v-else>
        <RouterView />
    </AppShell>
    <ToastHost />
</template>
