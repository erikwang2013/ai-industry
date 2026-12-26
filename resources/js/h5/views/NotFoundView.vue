<script setup lang="ts">
import { useRouter } from 'vue-router';

const router = useRouter();
</script>

<template>
    <div class="state">
        <div class="notfound-code" aria-hidden="true">404</div>
        <p class="page-title" style="margin: 0">页面不存在</p>
        <p>你访问的页面可能已移动或删除，请返回待办继续操作。</p>
        <div class="btn-row" style="justify-content: center; margin-top: 6px">
            <button type="button" class="btn btn-secondary" @click="router.back()">返回上一页</button>
            <RouterLink to="/todos" class="btn btn-primary">回到待办</RouterLink>
        </div>
    </div>
</template>
