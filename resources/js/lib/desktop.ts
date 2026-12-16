import type { ViewerState } from '@/types/shell';

export type DesktopTabStatus = 'none' | 'working' | 'needsYou' | 'failed';

/** What the Mac app's main window offers a page of the installation itself; absent in a browser and on previews. */
export type YakDesktopBridge = {
    version: string;
    setTabStatus(status: DesktopTabStatus): void;
    restartToUpdate(): void;
    /** Calls back with the version when an update is ready to install, now or later; returns the unsubscribe. */
    onUpdateReady(callback: (version: string) => void): () => void;
};

export function desktopBridge(): YakDesktopBridge | null {
    return (globalThis as { yakDesktop?: YakDesktopBridge }).yakDesktop ?? null;
}

/** The tab's dot says what the thread list's state says: accent when it is your move, blue while it works. */
export function tabStatusForThread(viewerState: ViewerState | null): DesktopTabStatus {
    switch (viewerState) {
        case 'needs_you':
        case 'review_for_you':
        case 'ready_to_merge':
        case 'your_turn':
            return 'needsYou';
        case 'working':
        case 'checks_running':
            return 'working';
        default:
            return 'none';
    }
}
