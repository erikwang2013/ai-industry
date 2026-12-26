import { fileURLToPath, URL } from 'node:url';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';

export default defineConfig(({ mode }) => {
    // Mobile H5/PWA build: `npm run build:h5` -> public/h5 (served at /h5/).
    if (mode === 'h5') {
        return {
            base: '/h5/',
            plugins: [vue()],
            publicDir: 'resources/h5/public',
            resolve: {
                alias: {
                    '@h5': fileURLToPath(new URL('./resources/js/h5', import.meta.url)),
                },
            },
            build: {
                outDir: 'public/h5',
                emptyOutDir: true,
                manifest: true,
                target: 'es2020',
                rollupOptions: {
                    input: fileURLToPath(new URL('./resources/js/h5/main.ts', import.meta.url)),
                },
            },
            server: {
                port: 5174,
                proxy: {
                    '/api': 'http://127.0.0.1:8000',
                },
            },
        };
    }

    return {
        plugins: [
            laravel({
                input: ['resources/css/app.css', 'resources/js/app.js'],
                refresh: true,
                fonts: [
                    bunny('Instrument Sans', {
                        weights: [400, 500, 600],
                    }),
                ],
            }),
            tailwindcss(),
        ],
        server: {
            watch: {
                ignored: ['**/storage/framework/views/**'],
            },
        },
    };
});
