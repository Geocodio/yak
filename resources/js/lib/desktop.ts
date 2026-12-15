import { toneOf } from '../components/threads/board/boardWords.ts';
import type { BoardRowState } from '@/types/redesign';
import type { ThreadRequestStatus } from '@/types/threads';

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

/** The tab's dot says what the thread list's dot says: accent needs you, red failed, blue working. */
export function tabStatusForThread(thread: { status: Pick<ThreadRequestStatus, 'key'>; hasFailed: boolean }): DesktopTabStatus {
    const key = thread.status.key;
    if (key === 'needs_you' || key === 'waiting_for_co_owner') {
        return 'needsYou';
    }
    if (thread.hasFailed) {
        return 'failed';
    }
    const tone = toneOf(key as BoardRowState);

    return tone === 'accent' ? 'needsYou' : tone === 'fail' ? 'failed' : tone === 'info' ? 'working' : 'none';
}
