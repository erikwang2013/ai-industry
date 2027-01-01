import { afterEach, describe, expect, it } from 'vitest';
import { apiLocale, getLocale, setLocale, t } from '@h5/lib/i18n';

describe('h5 i18n', () => {
    afterEach(() => {
        setLocale('zh-CN', false);
    });

    it('uses English base keys and switches to Chinese translations', () => {
        setLocale('en', false);
        expect(getLocale()).toBe('en');
        expect(apiLocale()).toBe('en');
        expect(t('Sign In')).toBe('Sign In');
        expect(t('{0} succeeded', ['Approve'])).toBe('Approve succeeded');

        setLocale('zh-CN', false);
        expect(getLocale()).toBe('zh-CN');
        expect(apiLocale()).toBe('zh_CN');
        expect(t('Sign In')).toBe('登录');
        expect(t('{0} succeeded', ['通过'])).toBe('通过成功');
    });
});
