import { defineConfig } from 'vitest/config';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
    plugins: [vue()],
    resolve: {
        alias: {
            '@h5': new URL('./resources/js/h5', import.meta.url).pathname,
        },
    },
    test: {
        environment: 'jsdom',
        include: ['tests/h5/**/*.spec.ts'],
        setupFiles: ['./tests/h5/setup.ts'],
        restoreMocks: true,
    },
});
