import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import ApprovalCard from '@h5/components/ApprovalCard.vue';
import StateBlock from '@h5/components/StateBlock.vue';
import ToastHost from '@h5/components/ToastHost.vue';
import LoginView from '@h5/views/LoginView.vue';
import { auth } from '@h5/lib/auth';
import type { ApprovalCardItem } from '@h5/lib/business';
import { setLocale } from '@h5/lib/i18n';
import { showToast, toast, toastState } from '@h5/lib/toast';

function approvalItem(patch: Partial<ApprovalCardItem> = {}): ApprovalCardItem {
    return {
        id: 'leave_request:9',
        businessType: 'leave_request',
        businessId: 9,
        title: '张三请假 3 天',
        summary: '年假申请',
        status: 'pending',
        statusLabel: '待审批',
        timeoutState: 'ok',
        timeoutLabel: '正常',
        cardType: 'approval',
        cardLabel: '审批卡',
        submitterName: '张三',
        nodeName: '部门经理',
        submittedAt: '2026-01-01T08:00:00Z',
        version: 2,
        source: 'inbox',
        raw: {},
        ...patch,
    };
}

describe('ApprovalCard', () => {
    it('renders business card details and emits open on click', async () => {
        const item = approvalItem({ timeoutState: 'escalate_due', timeoutLabel: '待升级' });
        const wrapper = mount(ApprovalCard, { props: { item, timezone: 'Asia/Shanghai' } });

        expect(wrapper.text()).toContain('张三请假 3 天');
        expect(wrapper.text()).toContain('待审批');
        expect(wrapper.text()).toContain('审批卡');
        expect(wrapper.text()).toContain('申请人：张三');
        expect(wrapper.text()).toContain('当前节点：部门经理');
        expect(wrapper.text()).toContain('待升级');
        expect(wrapper.text()).toContain('2026-01-01 16:00');

        await wrapper.trigger('click');
        expect(wrapper.emitted('open')?.[0]).toEqual([item]);
    });

    it('styles task/confirmation chips and omits empty metadata', () => {
        const task = mount(ApprovalCard, {
            props: { item: approvalItem({ cardType: 'task', cardLabel: '任务卡', summary: '', submitterName: '', nodeName: '', submittedAt: '', timeoutState: 'ok' }) },
        });
        expect(task.find('.chip-warning').exists()).toBe(true);
        expect(task.find('.summary').exists()).toBe(false);
        expect(task.text()).not.toContain('申请人');
        expect(task.text()).not.toContain('待升级');
    });

    it('updates labels reactively when the locale switches', async () => {
        const wrapper = mount(ApprovalCard, { props: { item: approvalItem() } });
        expect(wrapper.text()).toContain('待审批');
        expect(wrapper.text()).toContain('审批卡');

        setLocale('en', false);
        await nextTick();
        expect(wrapper.text()).toContain('Pending Approval');
        expect(wrapper.text()).toContain('Approval Card');
        expect(wrapper.text()).toContain('Applicant: ');

        setLocale('zh-CN', false);
        await nextTick();
        expect(wrapper.text()).toContain('待审批');
        wrapper.unmount();
    });
});

describe('StateBlock', () => {
    it('shows loading, error with retry, empty and slot states', async () => {
        const loading = mount(StateBlock, { props: { loading: true, loadingText: '加载中…' } });
        expect(loading.text()).toContain('加载中…');
        expect(loading.attributes('role')).toBe('status');

        const error = mount(StateBlock, { props: { error: '加载失败' } });
        expect(error.text()).toContain('加载失败');
        await error.find('button').trigger('click');
        expect(error.emitted('retry')).toHaveLength(1);

        const empty = mount(StateBlock, { props: { empty: true, emptyText: '暂无数据' } });
        expect(empty.text()).toContain('暂无数据');

        const content = mount(StateBlock, { slots: { default: '<p>内容</p>' } });
        expect(content.text()).toContain('内容');
    });
});

describe('ToastHost', () => {
    beforeEach(() => {
        toastState.items.splice(0, toastState.items.length);
    });
    afterEach(() => {
        toastState.items.splice(0, toastState.items.length);
    });

    it('renders toasts and dismisses them', async () => {
        showToast('已保存', 'success', 0);
        toast.error('保存失败');
        const wrapper = mount(ToastHost);

        expect(wrapper.findAll('.toast')).toHaveLength(2);
        expect(wrapper.find('.toast-error').attributes('role')).toBe('alert');
        expect(wrapper.text()).toContain('已保存');

        await wrapper.find('.toast-error button').trigger('click');
        expect(wrapper.findAll('.toast')).toHaveLength(1);
    });

    it('collapses duplicate consecutive messages', () => {
        showToast('重复提示', 'info', 0);
        showToast('重复提示', 'info', 0);
        expect(toastState.items).toHaveLength(1);
    });
});

describe('LoginView', () => {
    async function mountLogin() {
        const router = createRouter({
            history: createMemoryHistory(),
            routes: [
                { path: '/login', component: LoginView },
                { path: '/todos', component: { template: '<div>todos</div>' } },
                { path: '/change-password', component: { template: '<div>change</div>' } },
            ],
        });
        await router.push('/login');
        await router.isReady();
        const wrapper = mount(LoginView, { global: { plugins: [router] } });
        return { router, wrapper };
    }

    beforeEach(() => {
        auth.clearLocal();
        sessionStorage.clear();
        localStorage.clear();
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        auth.clearLocal();
        sessionStorage.clear();
    });

    it('shows client validation errors without calling the API', async () => {
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);
        const setup = await mountLogin();

        await setup.wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(setup.wrapper.text()).toContain('请输入用户名');
        expect(setup.wrapper.text()).toContain('请输入密码');
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('redirects to forced password change when must_change_password is returned', async () => {
        const fetchMock = vi.fn(async () => new Response(JSON.stringify({
            code: 0,
            message: 'ok',
            data: {
                token: 'tok-123',
                expires_at: '2099-01-01T00:00:00Z',
                must_change_password: true,
                user: { id: 1, username: 'zhangsan', tenant_id: 2, tenant_code: 't1', must_change_password: true },
            },
        }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        vi.stubGlobal('fetch', fetchMock);
        const setup = await mountLogin();

        await setup.wrapper.find('#login-tenant').setValue('t1');
        await setup.wrapper.find('#login-username').setValue('zhangsan');
        await setup.wrapper.find('#login-password').setValue('Passw0rd!234');
        await setup.wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
        expect(url).toBe('/api/v1/auth/login');
        expect(JSON.parse(String(init.body))).toEqual({ username: 'zhangsan', password: 'Passw0rd!234', tenant_code: 't1' });

        expect(auth.isAuthenticated.value).toBe(true);
        expect(auth.mustChangePassword.value).toBe(true);
        expect(setup.router.currentRoute.value.path).toBe('/change-password');
        expect(setup.router.currentRoute.value.query.redirect).toBe('/todos');
        expect(sessionStorage.getItem('h5:session')).toContain('tok-123');
        // Passwords must never be persisted.
        expect(sessionStorage.getItem('h5:session')).not.toContain('Passw0rd!234');
        expect(JSON.stringify(localStorage)).not.toContain('Passw0rd!234');
    });

    it('maps invalid credentials to a form error and stays on login', async () => {
        const fetchMock = vi.fn(async () => new Response(JSON.stringify({
            code: 'INVALID_CREDENTIALS',
            message: 'Invalid credentials',
            data: null,
        }), { status: 401, headers: { 'Content-Type': 'application/json' } }));
        vi.stubGlobal('fetch', fetchMock);
        const setup = await mountLogin();

        await setup.wrapper.find('#login-username').setValue('zhangsan');
        await setup.wrapper.find('#login-password').setValue('wrong-password');
        await setup.wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(setup.wrapper.text()).toContain('用户名或密码错误，请重新输入');
        expect(auth.isAuthenticated.value).toBe(false);
        expect(setup.router.currentRoute.value.path).toBe('/login');
        expect(sessionStorage.getItem('h5:session')).toBeNull();
    });

    it('switches language reactively on the login page without reloading', async () => {
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);
        const setup = await mountLogin();
        expect(setup.wrapper.text()).toContain('登录');

        await setup.wrapper.find('.link-btn').trigger('click');
        await flushPromises();

        expect(setup.wrapper.text()).toContain('Sign In');
        expect(setup.wrapper.text()).toContain('Username');
        expect(fetchMock).not.toHaveBeenCalled();
        setLocale('zh-CN', false);
    });

    it('asks for an MFA code and sends it when the account has MFA enabled', async () => {
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(new Response(JSON.stringify({
                code: 'MFA_REQUIRED',
                message: 'Multi-factor authentication code is required.',
                data: null,
            }), { status: 401, headers: { 'Content-Type': 'application/json' } }))
            .mockResolvedValueOnce(new Response(JSON.stringify({
                code: 0,
                message: 'ok',
                data: {
                    token: 'tok-mfa',
                    expires_at: '2099-01-01T00:00:00Z',
                    must_change_password: false,
                    user: { id: 1, username: 'zhangsan', tenant_id: 2, tenant_code: 't1', must_change_password: false },
                },
            }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        vi.stubGlobal('fetch', fetchMock);
        const setup = await mountLogin();

        await setup.wrapper.find('#login-tenant').setValue('t1');
        await setup.wrapper.find('#login-username').setValue('zhangsan');
        await setup.wrapper.find('#login-password').setValue('Passw0rd!234');
        await setup.wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(setup.wrapper.text()).toContain('请输入双因子认证动态码');
        expect(setup.router.currentRoute.value.path).toBe('/login');

        await setup.wrapper.find('#login-mfa-code').setValue('123456');
        await setup.wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        const [, init] = fetchMock.mock.calls[1] as unknown as [string, RequestInit];
        expect(JSON.parse(String(init.body))).toMatchObject({ username: 'zhangsan', mfa_code: '123456' });
        expect(auth.isAuthenticated.value).toBe(true);
        expect(setup.router.currentRoute.value.path).toBe('/todos');
    });
});
