import { EventEmitter } from 'node:events';
import { vi } from 'vitest';
import type { NoticeView } from '../notices/Notices';

/** A `WebContents` with the few methods the shell uses; events are emitted by the test. */
export class FakeContents extends EventEmitter {
    loadURL = vi.fn((_url: string, _options?: unknown) => Promise.resolve());
    loadFile = vi.fn((_file: string, _options: { query: Record<string, string> }) => Promise.resolve());
    focus = vi.fn();
    close = vi.fn();
    destroyed = false;

    isDestroyed(): boolean {
        return this.destroyed;
    }
}

export class FakeView {
    readonly webContents = new FakeContents();
    visible = true;
    setVisible(isVisible: boolean): void {
        this.visible = isVisible;
    }
    setBounds(): void {}
}

/** The notices of a fake window, as the shell wires them. */
export function fakeNoticeDependencies(overrides: { activeTabId?: number | null; tabIds?: number[]; heldHiddenTabIds?: number[] } = {}): {
    dependencies: ConstructorParameters<typeof import('../notices/Notices').Notices>[0];
    created: FakeView[];
    actions: [number, string][];
} {
    const created: FakeView[] = [];
    const actions: [number, string][] = [];
    const tabIds = overrides.tabIds ?? [1];
    return {
        created,
        actions,
        dependencies: {
            createView: () => {
                const view = new FakeView();
                created.push(view);
                return view as unknown as NoticeView;
            },
            noticePage: 'notice.html',
            addToWindow: () => undefined,
            removeFromWindow: () => undefined,
            layout: () => undefined,
            hasTab: (tabId) => tabIds.includes(tabId),
            installationIdOfTab: () => 'installation-a',
            activeTabId: () => overrides.activeTabId ?? 1,
            isHeldHidden: (tabId) => overrides.heldHiddenTabIds?.includes(tabId) ?? false,
            focusTab: () => undefined,
            onAction: (tabId, action) => actions.push([tabId, action]),
        },
    };
}
