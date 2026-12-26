import { ApiClient } from './http';
import { getRuntimeConfig } from './runtime';

let tokenGetter: () => string | null = () => null;

export const api = new ApiClient({
    baseUrl: getRuntimeConfig().apiBaseUrl,
    getToken: () => tokenGetter(),
    timeoutMs: 20000,
});

export function bindTokenGetter(getter: () => string | null): void {
    tokenGetter = getter;
    api.setTokenGetter(getter);
}
