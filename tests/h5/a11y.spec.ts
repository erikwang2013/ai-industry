import { describe, expect, it } from 'vitest';
import { trapTabKey } from '@h5/lib/a11y';

function makeDialog(): { container: HTMLDivElement; first: HTMLButtonElement; last: HTMLButtonElement; event: (shiftKey?: boolean) => KeyboardEvent } {
    const container = document.createElement('div');
    container.tabIndex = -1;
    const first = document.createElement('button');
    first.textContent = 'first';
    const last = document.createElement('button');
    last.textContent = 'last';
    container.append(first, last);
    document.body.appendChild(container);
    const event = (shiftKey = false): KeyboardEvent => {
        const evt = new KeyboardEvent('keydown', { key: 'Tab', shiftKey, cancelable: true });
        trapTabKey(evt, container);
        return evt;
    };
    return { container, first, last, event };
}

describe('trapTabKey', () => {
    it('wraps from last to first on Tab', () => {
        const { container, first, last, event } = makeDialog();
        last.focus();
        const evt = event();
        expect(evt.defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(first);
        container.remove();
    });

    it('wraps from first to last on Shift+Tab', () => {
        const { container, first, last, event } = makeDialog();
        first.focus();
        const evt = event(true);
        expect(evt.defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(last);
        container.remove();
    });

    it('leaves Tab between inner elements alone', () => {
        const { container, first, last, event } = makeDialog();
        first.focus();
        const evt = event();
        expect(evt.defaultPrevented).toBe(false);
        expect(document.activeElement).toBe(first);
        last.remove();
        container.remove();
    });

    it('focuses the container when it has no focusable children', () => {
        const container = document.createElement('div');
        container.tabIndex = -1;
        document.body.appendChild(container);
        const evt = new KeyboardEvent('keydown', { key: 'Tab', cancelable: true });
        trapTabKey(evt, container);
        expect(evt.defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(container);
        container.remove();
    });
});
