import { locale, revision, t } from './lib/i18n';
import { watch } from 'vue';
import { createRouter, createWebHistory, type RouteMeta, type RouteRecordRaw } from 'vue-router';
import { auth } from './lib/auth';
import { safeInternalPath } from './lib/util';

declare module 'vue-router' {
    interface RouteMeta {
        titleKey?: string;
        title?: string;
        bare?: boolean;
        requiresAuth?: boolean;
    }
}

const routes: RouteRecordRaw[] = [
    {
        path: '/login',
        name: 'login',
        component: () => import('./views/LoginView.vue'),
        meta: { titleKey: 'Sign In', bare: true },
    },
    {
        path: '/change-password',
        name: 'change-password',
        component: () => import('./views/ChangePasswordView.vue'),
        meta: { titleKey: 'Change Password', bare: true, requiresAuth: true },
    },
    { path: '/', redirect: '/todos' },
    {
        path: '/todos',
        name: 'todos',
        component: () => import('./views/TodosView.vue'),
        meta: { titleKey: 'Todos', requiresAuth: true },
    },
    {
        path: '/approvals/:businessType/:businessId',
        name: 'approval-detail',
        component: () => import('./views/ApprovalDetailView.vue'),
        meta: { titleKey: 'Approval Details', requiresAuth: true },
    },
    {
        path: '/forms/:code',
        name: 'form',
        component: () => import('./views/FormView.vue'),
        meta: { titleKey: 'Fill Form', requiresAuth: true },
    },
    {
        path: '/scan',
        name: 'scan',
        component: () => import('./views/ScanView.vue'),
        meta: { titleKey: 'Scan & Supplement', requiresAuth: true },
    },
    {
        path: '/notifications',
        name: 'notifications',
        component: () => import('./views/NotificationsView.vue'),
        meta: { titleKey: 'Notifications', requiresAuth: true },
    },
    {
        path: '/me/notification-preferences',
        name: 'notification-preferences',
        component: () => import('./views/NotificationPreferencesView.vue'),
        meta: { titleKey: 'Notification Preferences', requiresAuth: true },
    },
    {
        path: '/me',
        name: 'me',
        component: () => import('./views/ProfileView.vue'),
        meta: { titleKey: 'My', requiresAuth: true },
    },
    {
        path: '/:pathMatch(.*)*',
        name: 'not-found',
        component: () => import('./views/NotFoundView.vue'),
        meta: { titleKey: 'Page Not Found' },
    },
];

const router = createRouter({
    history: createWebHistory(import.meta.env.BASE_URL),
    routes,
    scrollBehavior: () => ({ top: 0 }),
});

router.beforeEach((to) => {
    const authenticated = auth.isAuthenticated.value;
    if (to.meta.requiresAuth && !authenticated) {
        return { path: '/login', query: { redirect: to.fullPath } };
    }
    if (authenticated && to.path === '/login') {
        const redirect = safeInternalPath(to.query.redirect) ?? '/todos';
        if (auth.mustChangePassword.value) {
            return { path: '/change-password', query: { redirect } };
        }
        return redirect === '/change-password' ? '/todos' : redirect;
    }
    if (authenticated && auth.mustChangePassword.value && to.path !== '/change-password') {
        return { path: '/change-password', query: { redirect: to.fullPath } };
    }
    return true;
});

function applyDocumentTitle(meta: RouteMeta): void {
    if (typeof document === 'undefined') return;
    const key = meta.titleKey ?? meta.title;
    document.title = typeof key === 'string' && key !== ''
        ? t('{0} · AI Industry', [t(key)])
        : t('AI Industry');
}

router.afterEach((to) => applyDocumentTitle(to.meta));

watch([locale, revision], () => applyDocumentTitle(router.currentRoute.value.meta));

export default router;
