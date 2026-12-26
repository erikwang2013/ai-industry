import { reactive } from 'vue';

export type ToastType = 'info' | 'success' | 'error';

export interface ToastItem {
    id: number;
    type: ToastType;
    message: string;
}

export const toastState = reactive<{ items: ToastItem[] }>({ items: [] });

let nextId = 1;

export function dismissToast(id: number): void {
    const index = toastState.items.findIndex((item) => item.id === id);
    if (index !== -1) toastState.items.splice(index, 1);
}

export function showToast(message: string, type: ToastType = 'info', duration = type === 'error' ? 5000 : 3000): number {
    const text = String(message ?? '').trim();
    if (text === '') return 0;
    // Collapse identical consecutive toasts so rapid retries do not stack.
    const duplicate = toastState.items.find((item) => item.message === text && item.type === type);
    if (duplicate) {
        dismissToast(duplicate.id);
    }
    const id = nextId;
    nextId += 1;
    toastState.items.push({ id, type, message: text });
    if (toastState.items.length > 4) toastState.items.shift();
    if (duration > 0 && typeof window !== 'undefined') {
        window.setTimeout(() => dismissToast(id), duration);
    }
    return id;
}

export const toast = {
    info: (message: string) => showToast(message, 'info'),
    success: (message: string) => showToast(message, 'success'),
    error: (message: string) => showToast(message, 'error'),
};
