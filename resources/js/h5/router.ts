import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router';
import { auth } from './lib/auth';
import { safeInternalPath } from './lib/util';

declare module 'vue-router' {
    interface RouteMeta {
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
        meta: { title: '登录', bare: true },
    },
    {
        path: '/change-password',
        name: 'change-password',
        component: () => import('./views/ChangePasswordView.vue'),
        meta: { title: '修改密码', bare: true, requiresAuth: true },
    },
    { path: '/', redirect: '/todos' },
    {
        path: '/todos',
        name: 'todos',
        component: () => import('./views/TodosView.vue'),
        meta: { title: '待办', requiresAuth: true },
    },
    {
        path: '/approvals/:businessType/:businessId',
        name: 'approval-detail',
        component: () => import('./views/ApprovalDetailView.vue'),
        meta: { title: '审批详情', requiresAuth: true },
    },
    {
        path: '/forms/:code',
        name: 'form',
        component: () => import('./views/FormView.vue'),
        meta: { title: '填写表单', requiresAuth: true },
    },
    {
        path: '/scan',
        name: 'scan',
        component: () => import('./views/ScanView.vue'),
        meta: { title: '扫码与补充', requiresAuth: true },
    },
    {
        path: '/notifications',
        name: 'notifications',
        component: () => import('./views/NotificationsView.vue'),
        meta: { title: '消息中心', requiresAuth: true },
    },
    {
        path: '/me/notification-preferences',
        name: 'notification-preferences',
        component: () => import('./views/NotificationPreferencesView.vue'),
        meta: { title: '通知偏好', requiresAuth: true },
    },
    {
        path: '/me',
        name: 'me',
        component: () => import('./views/ProfileView.vue'),
        meta: { title: '我的', requiresAuth: true },
    },
    {
        path: '/:pathMatch(.*)*',
        name: 'not-found',
        component: () => import('./views/NotFoundView.vue'),
        meta: { title: '页面不存在' },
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

router.afterEach((to) => {
    if (typeof document === 'undefined') return;
    document.title = typeof to.meta.title === 'string' && to.meta.title !== ''
        ? `${to.meta.title} · 行业智脑`
        : '行业智脑';
});

export default router;
