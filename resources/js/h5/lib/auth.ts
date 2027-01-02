import { hasStoredLocale, normalizeLocale, preloadLocale, setLocale, t } from './i18n';
import { computed, reactive } from 'vue';
import { clearDictionaryCache } from './business';
import { api, bindTokenGetter } from './client';
import {
    clearScope,
    clearStoredSession,
    purgeOtherScopes,
    readSession,
    userScope,
    writeSession,
    type ScopeUser,
} from './storage';

export interface AuthRole {
    id?: number;
    role_code: string;
    name?: string;
    archetype?: string;
    is_readonly?: boolean;
}

export interface AuthUser extends ScopeUser {
    id: number;
    username: string;
    name?: string;
    mobile?: string | null;
    email?: string | null;
    tenant_id: number;
    tenant_code?: string | null;
    timezone?: string | null;
    locale?: string | null;
    user_locale?: string | null;
    must_change_password?: boolean;
    roles?: AuthRole[];
}

export interface LoginResult {
    token: string;
    expires_at: string | null;
    must_change_password: boolean;
    user: AuthUser;
}

export interface LoginInput {
    tenant_code?: string;
    username: string;
    password: string;
    mfa_code?: string;
}

export const authState = reactive<{
    token: string | null;
    expiresAt: string | null;
    user: AuthUser | null;
    ready: boolean;
}>({
    token: null,
    expiresAt: null,
    user: null,
    ready: false,
});

bindTokenGetter(() => authState.token);

/** Apply the server-side preference only when this browser has no explicit choice. */
async function applyServerLocale(user: AuthUser | null): Promise<void> {
    if (!user || hasStoredLocale()) return;
    const preference = normalizeLocale(user.user_locale ?? user.locale ?? null);
    if (!preference) return;
    if (preference === 'zh-CN') await preloadLocale(preference);
    if (!hasStoredLocale()) setLocale(preference, false);
}

export const auth = {
    state: authState,
    isAuthenticated: computed(() => typeof authState.token === 'string' && authState.token !== ''),
    mustChangePassword: computed(() => Boolean(authState.user?.must_change_password)),
    scope: computed(() => userScope(authState.user)),
    displayName: computed(() => authState.user?.name || authState.user?.username || ''),
    timezone: computed(() => authState.user?.timezone || 'Asia/Shanghai'),

    restore(): void {
        const stored = readSession();
        if (stored) {
            authState.token = stored.token;
            authState.expiresAt = stored.expiresAt;
            authState.user = (stored.user as AuthUser | null) ?? null;
            if (authState.user) purgeOtherScopes(userScope(authState.user));
            void applyServerLocale(authState.user);
        }
        authState.ready = true;
    },

    persist(): void {
        if (!authState.token) return;
        writeSession({
            token: authState.token,
            expiresAt: authState.expiresAt,
            user: authState.user,
        });
    },

    async login(input: LoginInput): Promise<LoginResult> {
        const payload: Record<string, string> = {
            username: input.username.trim(),
            password: input.password,
        };
        const tenantCode = input.tenant_code?.trim();
        if (tenantCode) payload.tenant_code = tenantCode;
        const mfaCode = input.mfa_code?.trim();
        if (mfaCode) payload.mfa_code = mfaCode;

        const data = await api.post<Partial<LoginResult>>('/auth/login', payload, {
            skipAuth: true,
            skipAuthHandler: true,
        });

        if (!data || typeof data.token !== 'string' || data.token === '' || !data.user) {
            throw new Error(t('Unexpected login response; please try again later'));
        }

        const user: AuthUser = {
            ...data.user,
            must_change_password: Boolean(data.must_change_password ?? data.user.must_change_password),
        };

        authState.token = data.token;
        authState.expiresAt = typeof data.expires_at === 'string' ? data.expires_at : null;
        authState.user = user;
        auth.persist();
        purgeOtherScopes(userScope(user));
        void applyServerLocale(user);

        return {
            token: data.token,
            expires_at: authState.expiresAt,
            must_change_password: Boolean(user.must_change_password),
            user,
        };
    },

    async refreshMe(): Promise<AuthUser | null> {
        if (!authState.token) return null;
        const user = await api.get<AuthUser>('/me');
        if (user && typeof user === 'object') {
            authState.user = user;
            auth.persist();
            void applyServerLocale(user);
            return user;
        }
        return authState.user;
    },

    async changePassword(oldPassword: string, newPassword: string): Promise<void> {
        await api.put('/me/password', {
            old_password: oldPassword,
            new_password: newPassword,
        });
        if (authState.user) {
            authState.user = { ...authState.user, must_change_password: false };
            auth.persist();
        }
    },

    async logout(): Promise<void> {
        const scope = userScope(authState.user);
        try {
            await api.post('/auth/logout', undefined, { skipAuthHandler: true });
        } catch {
            // Local session must always be cleared even if the server is unreachable.
        }
        clearScope(scope);
        auth.clearLocal();
    },

    async logoutAll(): Promise<void> {
        const scope = userScope(authState.user);
        try {
            await api.post('/auth/logout-all');
        } catch {
            // Local session must still be cleared when the server is unreachable.
        }
        clearScope(scope);
        auth.clearLocal();
    },

    clearLocal(): void {
        authState.token = null;
        authState.expiresAt = null;
        authState.user = null;
        clearStoredSession();
        // Dictionaries are cached per code at module level; a shared device
        // switching accounts must not see the previous tenant's options.
        clearDictionaryCache();
    },

    /** 401 handler: drop the expired token but keep scoped drafts for recovery after re-login. */
    handleUnauthorized(): void {
        if (!authState.token) return;
        auth.clearLocal();
    },

    hasRole(code: string): boolean {
        return (authState.user?.roles ?? []).some((role) => role.role_code === code);
    },

    hasAnyRole(codes: string[]): boolean {
        return (authState.user?.roles ?? []).some((role) => codes.includes(role.role_code));
    },

    isReadonly(): boolean {
        const roles = authState.user?.roles ?? [];
        return roles.length > 0 && roles.every((role) => role.is_readonly === true);
    },
};
