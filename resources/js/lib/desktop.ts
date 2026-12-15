import type { ThreadRequestStatus } from '@/types/threads';

export type DesktopTabStatus = 'none' | 'working' | 'needsYou' | 'failed';

/** What the Mac app's main window offers a page of the installation itself; absent in a browser and on previews. */
export type YakDesktopBridge = {
    version: string;
    setTabStatus(status: DesktopTabStatus): void;
    restartToUpdate(): void;
    /** Calls back with the version when an update is ready to install, now or later; returns the unsubscribe. */
    /** Calls back with whether the person can see this tab, now and at every change; the page's own visibility says nothing there. Returns the unsubscribe. */
    onShownChange(callback: (isShown: boolean) => void): () => void;
    onUpdateReady(callback: (version: string) => void): () => void;
};

export function desktopBridge(): YakDesktopBridge | null {
    return (globalThis as { yakDesktop?: YakDesktopBridge }).yakDesktop ?? null;
}

const STATUS_BY_KEY: Record<ThreadRequestStatus['key'], DesktopTabStatus> = {
    working: 'working',
    needs_you: 'needsYou',
    waiting_for_co_owner: 'needsYou',
    stopped: 'none',
    done: 'none',
    closed: 'none',
};

/** The tab's dot says what the thread list's dot says: accent needs you, red failed, blue working. */
export function tabStatusForThread(thread: { status: Pick<ThreadRequestStatus, 'key'>; hasFailed: boolean }): DesktopTabStatus {
    const status = STATUS_BY_KEY[thread.status.key];

    return status === 'needsYou' ? status : thread.hasFailed ? 'failed' : status;
}
