<script setup lang="ts">
import { t } from '../lib/i18n';
import { useRouter } from 'vue-router';

const router = useRouter();
</script>

<template>
    <div class="state">
        <div class="notfound-code" aria-hidden="true">404</div>
        <p class="page-title" style="margin: 0">{{ t('Page Not Found') }}</p>
        <p>{{ t('The page you accessed may have moved or been deleted. Return to your todos to continue.') }}</p>
        <div class="btn-row" style="justify-content: center; margin-top: 6px">
            <button type="button" class="btn btn-secondary" @click="router.back()">{{ t('Go Back') }}</button>
            <RouterLink to="/todos" class="btn btn-primary">{{ t('Back to Todos') }}</RouterLink>
        </div>
    </div>
</template>
