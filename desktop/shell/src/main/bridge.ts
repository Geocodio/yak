import { isSameOrigin } from './origin';

export type TabStatus = 'none' | 'working' | 'needsYou' | 'failed';

const TAB_STATUSES: readonly string[] = ['none', 'working', 'needsYou', 'failed'];

export function parseTabStatus(value: unknown): TabStatus | null {
    return typeof value === 'string' && TAB_STATUSES.includes(value) ? (value as TabStatus) : null;
}

/** The bridge belongs to pages of the installation itself; a preview or foreign page runs code the installation did not ship. */
export function isTrustedSender(senderUrl: string, installationOrigin: string): boolean {
    return isSameOrigin(senderUrl, installationOrigin);
}

export type BridgeSender = {
    isMainFrame: boolean;
    url: string;
    /** The tab that shows the sender; null when the sender is no tab of the window. */
    tab: { id: number; isPreview: boolean; installationOrigin: string } | null;
};

/** Only the main frame of a non-preview tab, on the installation's own origin, may use the bridge. */
export function isBridgeSender(sender: BridgeSender): boolean {
    return sender.tab !== null && !sender.tab.isPreview && sender.isMainFrame && isTrustedSender(sender.url, sender.tab.installationOrigin);
}

/** The tab and status of a setTabStatus message, or null when the sender may not set one or the status is unknown. */
export function acceptTabStatus(sender: BridgeSender, raw: unknown): { tabId: number; status: TabStatus } | null {
    const status = parseTabStatus(raw);
    if (status === null || sender.tab === null || !isBridgeSender(sender)) return null;
    return { tabId: sender.tab.id, status };
}

/** The strip's tabs, each with the dot its own page asked for. */
export function withTabStatuses<Tab extends { id: number }>(tabs: Tab[], statuses: ReadonlyMap<number, TabStatus>): (Tab & { status: TabStatus })[] {
    return tabs.map((tab) => ({ ...tab, status: statuses.get(tab.id) ?? 'none' }));
}

export type FrameFailure = { url: string; code: number; reason: string };

/** The Preview panel names its frame; on an idea the name also tells the page in it not to take the cursor. */
const PREVIEW_FRAME_NAMES: readonly string[] = ['yak-preview', 'yak-idea-page'];

/** A navigation that another one replaced. */
const ERR_ABORTED = -3;

type FramePlace = { name: string; isDirectChild: boolean } | null;

/** Whether a frame is the page's own Preview frame, not one inside the app or any other. */
export function isPreviewFrame(frame: FramePlace): frame is NonNullable<FramePlace> {
    return frame !== null && frame.isDirectChild && PREVIEW_FRAME_NAMES.includes(frame.name);
}

/**
 * What to tell the page about a frame that did not load, or null when it is not the page's own Preview frame. Chromium
 * shows such a frame as a white page and fires its load event, so the page cannot see the failure itself.
 */
export function previewFrameFailure(frame: FramePlace, url: string, code: number, reason: string): FrameFailure | null {
    if (!isPreviewFrame(frame) || code === ERR_ABORTED) return null;
    return { url, code, reason };
}
