import { getLocale, preloadLocale, t } from './lib/i18n';
import { createApp } from 'vue';
import App from './App.vue';
import router from './router';
import './styles.css';
import { auth } from './lib/auth';
import { api } from './lib/client';
import { bindNetworkListeners } from './lib/offline';
import { toast } from './lib/toast';

async function bootstrap(): Promise<void> {
    // Load the zh-CN dictionary chunk before the first render when needed.
    await preloadLocale(getLocale());
    auth.restore();
    bindNetworkListeners();

    api.setUnauthorizedHandler(() => {
        if (!auth.isAuthenticated.value) return;
        auth.handleUnauthorized();
        const current = router.currentRoute.value;
        if (current.path === '/login') return;
        const redirect = current.path !== '/change-password' ? current.fullPath : '';
        void router.replace({
            path: '/login',
            query: redirect !== '' ? { expired: '1', redirect } : { expired: '1' },
        });
    });

    const app = createApp(App);
    app.config.errorHandler = (error) => {
        if (import.meta.env.DEV) console.error(error);
        toast.error(t('Unexpected error; please try again later'));
    };
    app.use(router);
    app.mount('#app');

    if ('serviceWorker' in navigator && window.isSecureContext) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register('/h5/sw.js', { scope: '/h5/' }).catch(() => {
                // Offline shell is a progressive enhancement; ignore registration failures.
            });
        });
    }
}

void bootstrap();
