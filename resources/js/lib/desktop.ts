import type { ThreadListData, ThreadListRow, ViewerState } from '@/types/shell';

export type DesktopTabStatus = 'none' | 'working' | 'needsYou' | 'failed';

/** What the Mac app's main window offers a page of the installation itself; absent in a browser and on previews. */
export type YakDesktopBridge = {
    version: string;
    setTabStatus(status: DesktopTabStatus): void;
    restartToUpdate(): void;
    /** Calls back with the version when an update is ready to install, now or later; returns the unsubscribe. */
    onUpdateReady(callback: (version: string) => void): () => void;
    /** Calls back when the Preview panel's frame did not load; returns the unsubscribe. Absent in older versions of the Mac app. */
    onPreviewFrameFailed?(callback: (failure: { url: string; code: number; reason: string }) => void): () => void;
    /** Calls back each time a page did load in that frame, also after going back; returns the unsubscribe. Absent in older versions of the Mac app. */
    onPreviewFrameLoaded?(callback: () => void): () => void;
};

export function desktopBridge(): YakDesktopBridge | null {
    return (globalThis as { yakDesktop?: YakDesktopBridge }).yakDesktop ?? null;
}

/** The state the sidebar shows for a thread: its own row, or its row under a main thread or an idea; null when the list does not hold it. */
export function viewerStateInList(list: ThreadListData | null, threadId: string): ViewerState | null {
    const find = (rows: ThreadListRow[]): ThreadListRow | undefined => {
        for (const row of rows) {
            const found = row.id === threadId ? row : find([...row.children, ...(row.builds ?? [])]);

            if (found) {
                return found;
            }
        }

        return undefined;
    };
    // A row that a teammate claimed says what it asks of them, not of this person.
    const errorFixes = (list?.errorFixes ?? []).filter((row) => row.errorOwner?.isYou !== false);
    const rows = find([...(list?.starred ?? []), ...(list?.needsYou ?? []), ...(list?.needsOwner ?? []), ...(list?.threads ?? []), ...(list?.merged ?? []), ...(list?.snoozed ?? []), ...errorFixes]);

    return rows?.viewerState ?? null;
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
