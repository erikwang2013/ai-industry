import { describe, expect, it } from 'vitest';
import { ApiError } from '@h5/lib/http';
import { setLocale } from '@h5/lib/i18n';
import {
    channelLabel,
    errorMessage,
    formatBytes,
    formatDateTime,
    internalPathFromUrl,
    passwordPolicyError,
    safeExternalUrl,
    safeInternalPath,
    statusLabel,
    toRouterPath,
} from '@h5/lib/util';

describe('safeInternalPath / toRouterPath', () => {
    it('accepts in-app absolute paths and strips the /h5 mount prefix', () => {
        expect(safeInternalPath('/todos')).toBe('/todos');
        expect(safeInternalPath('/h5/todos')).toBe('/todos');
        expect(safeInternalPath('/h5/forms/leave?record_id=3#top')).toBe('/forms/leave?record_id=3#top');
        expect(safeInternalPath('/h5')).toBe('/todos');
        expect(toRouterPath('/h5/notifications')).toBe('/notifications');
        expect(toRouterPath('/approvals/x/1')).toBe('/approvals/x/1');
    });

    it('rejects external, protocol-relative and backslash redirects', () => {
        expect(safeInternalPath('https://evil.example/todos')).toBeNull();
        expect(safeInternalPath('//evil.example/todos')).toBeNull();
        expect(safeInternalPath('/\\evil.example')).toBeNull();
        expect(safeInternalPath('javascript:alert(1)')).toBeNull();
        expect(safeInternalPath('/todos\nInjected')).toBeNull();
        expect(safeInternalPath('')).toBeNull();
        expect(safeInternalPath(undefined)).toBeNull();
        expect(safeInternalPath(123)).toBeNull();
    });

    it('extracts same-origin paths from absolute URLs only', () => {
        const origin = window.location.origin;
        expect(internalPathFromUrl(`${origin}/h5/approvals/leave/9?source=inbox`)).toBe('/approvals/leave/9?source=inbox');
        expect(internalPathFromUrl('/h5/scan')).toBe('/scan');
        expect(internalPathFromUrl('https://evil.example/h5/todos')).toBeNull();
        expect(internalPathFromUrl('javascript:alert(1)')).toBeNull();
        expect(internalPathFromUrl('')).toBeNull();
    });
});

describe('safeExternalUrl', () => {
    it('allows https only', () => {
        expect(safeExternalUrl('https://example.com/a?b=1')).toBe('https://example.com/a?b=1');
        expect(safeExternalUrl('http://example.com')).toBeNull();
        expect(safeExternalUrl('javascript:alert(1)')).toBeNull();
        expect(safeExternalUrl('data:text/html,hi')).toBeNull();
        expect(safeExternalUrl('//example.com')).toBeNull();
        expect(safeExternalUrl('/relative')).toBeNull();
        expect(safeExternalUrl(null)).toBeNull();
    });
});

describe('errorMessage', () => {
    it('maps known API error codes to Chinese messages', () => {
        expect(errorMessage(new ApiError('INVALID_CREDENTIALS', 'bad', 401))).toBe('用户名或密码错误');
        expect(errorMessage(new ApiError('PREFERENCE_LOCKED', 'locked', 422))).toBe('必达通知不可关闭');
        expect(errorMessage(new ApiError('SELF_APPROVAL_FORBIDDEN', 'x', 403))).toBe('不能审批本人提交的申请');
        expect(errorMessage(new ApiError('RATE_LIMITED', 'x', 429))).toBe('操作过于频繁，请稍后重试');
    });

    it('prefers a friendly first field error on validation failures', () => {
        const apiError = new ApiError('VALIDATION_FAILED', 'failed', 422, { name: ['名称不能为空'] });
        expect(errorMessage(apiError)).toBe('名称不能为空');
        const internal = new ApiError('VALIDATION_FAILED', 'failed', 422, { data: ['Field [data.x] is invalid'] });
        expect(errorMessage(internal)).toBe('请检查填写内容');
    });

    it('never leaks stack traces or multi-line raw messages', () => {
        expect(errorMessage(new Error('Error: boom\n    at foo (bundle.js:1:2)'))).toBe('操作失败，请稍后重试');
        expect(errorMessage(new Error('x'.repeat(200) + ' token=abc'))).toBe('操作失败，请稍后重试');
        expect(errorMessage('nope')).toBe('操作失败，请稍后重试');
        expect(errorMessage(new ApiError('UNKNOWN_CODE', '原始英文错误', 400))).toBe('原始英文错误');
    });
});

describe('passwordPolicyError', () => {
    it('mirrors backend policy: min 10 chars and 3 of 4 categories', () => {
        expect(passwordPolicyError('Ab1!short')).toContain('至少 10 位');
        expect(passwordPolicyError('abcdefghij')).toContain('至少 3 类');
        expect(passwordPolicyError('abcdefgh12')).toContain('至少 3 类');
        expect(passwordPolicyError('abcdefgh12!')).toBeNull();
        expect(passwordPolicyError('Abcdefgh12')).toBeNull();
        expect(passwordPolicyError('ABCDEfghij')).toContain('至少 3 类');
        expect(passwordPolicyError('ABCDEfghij1')).toBeNull();
        expect(passwordPolicyError('Abcdefgh1!')).toBeNull();
    });
});

describe('formatting helpers', () => {
    it('formats dates in the tenant timezone', () => {
        expect(formatDateTime('2026-01-02T03:04:05Z', 'Asia/Shanghai')).toBe('2026-01-02 11:04');
        expect(formatDateTime('2026-01-02T23:30:00Z', 'UTC')).toBe('2026-01-02 23:30');
        expect(formatDateTime('not-a-date')).toBe('not-a-date');
        expect(formatDateTime(null)).toBe('—');
        expect(formatDateTime('', 'UTC')).toBe('—');
    });

    it('recomputes error and status labels after a locale switch', () => {
        setLocale('en', false);
        expect(errorMessage(new ApiError('INVALID_CREDENTIALS', 'bad', 401))).toBe('Incorrect username or password');
        expect(channelLabel('wecom')).toBe('WeCom');
        expect(statusLabel('pending')).toBe('Pending Approval');
        expect(channelLabel('')).toBe('Not specified');

        setLocale('zh-CN', false);
        expect(errorMessage(new ApiError('INVALID_CREDENTIALS', 'bad', 401))).toBe('用户名或密码错误');
        expect(channelLabel('wecom')).toBe('企业微信');
        expect(statusLabel('pending')).toBe('待审批');
        expect(channelLabel('')).toBe('不指定');
    });

    it('formats bytes and labels', () => {
        expect(formatBytes(512)).toBe('512 B');
        expect(formatBytes(2048)).toBe('2.0 KB');
        expect(formatBytes(1024 * 1024 * 3)).toBe('3.0 MB');
        expect(formatBytes(-1)).toBe('');
        expect(channelLabel('wecom')).toBe('企业微信');
        expect(channelLabel('unknown')).toBe('unknown');
        expect(statusLabel('pending')).toBe('待审批');
        expect(statusLabel('')).toBe('未知状态');
    });
});
