import { beforeEach } from 'vitest';
import { setLocale } from '@h5/lib/i18n';

// Existing H5 expectations assert the Chinese translation; locate before test modules import.
setLocale('zh-CN', false);

beforeEach(() => {
    setLocale('zh-CN', false);
});
