import { beforeEach } from 'vitest';
import zhCN from '@h5/lib/i18n-zh-CN';
import { primeTranslations, setLocale } from '@h5/lib/i18n';

// Existing H5 expectations assert the Chinese translation; prime before test modules import.
primeTranslations(zhCN);
setLocale('zh-CN', false);

beforeEach(() => {
    setLocale('zh-CN', false);
});
