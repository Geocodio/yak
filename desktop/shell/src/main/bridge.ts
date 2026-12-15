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

/** Electron reports a tab's page as hidden whatever the window shows, so the shell says whether the person can see the tab: it is the active tab of a window that is shown and not minimized. */
export function isTabShown(state: { isActive: boolean; isWindowVisible: boolean; isWindowMinimized: boolean }): boolean {
    return state.isActive && state.isWindowVisible && !state.isWindowMinimized;
}
