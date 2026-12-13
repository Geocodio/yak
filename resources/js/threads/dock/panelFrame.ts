/** The query that makes a thread page draw itself for the frame of the side panel: no sidebar, no rail, a compact header. */
export const PANEL_FRAME_QUERY = 'panel=1';

/** The name of the frame's window. It stays when an action in the frame answers with an address that has no query. */
export const PANEL_FRAME_NAME = 'yak-sub-thread';

/** A sub-thread opens beside its parent from this width; below it the page opens in full. */
export const PANEL_FRAME_MIN_WIDTH = 1024;

const SUB_THREAD_PANEL_PREFIX = 'thread:';

export function subThreadPanelId(threadId: string): string {
    return `${SUB_THREAD_PANEL_PREFIX}${threadId}`;
}

/** The thread id a dock panel id names, or null for any other panel. */
export function subThreadIdOfPanel(panelId: string | null): string | null {
    return panelId !== null && panelId.startsWith(SUB_THREAD_PANEL_PREFIX) ? panelId.slice(SUB_THREAD_PANEL_PREFIX.length) : null;
}

/** The address a thread page has inside the frame. */
export function panelFrameUrl(pageUrl: string): string {
    return `${pageUrl}${pageUrl.includes('?') ? '&' : '?'}${PANEL_FRAME_QUERY}`;
}

/** True when an Inertia page url asks for the frame layout, or the page is drawn in the frame. */
export function isPanelFrameUrl(url: string, windowName: string = typeof window === 'undefined' ? '' : window.name): boolean {
    const query = url.split('#')[0].split('?')[1] ?? '';

    return windowName === PANEL_FRAME_NAME || new URLSearchParams(query).get('panel') === '1';
}

/** Goes to another page in the full window, also from the frame: another site refuses to be shown in one. */
export function leavePage(url: string): void {
    (window.top ?? window).location.assign(url);
}

/** What the page in the frame tells the page that holds it. */
export type FrameMessage = { source: 'yak-panel-frame'; type: 'thread'; threadId: string } | { source: 'yak-panel-frame'; type: 'close' };

export function isFrameMessage(data: unknown): data is FrameMessage {
    if (typeof data !== 'object' || data === null) {
        return false;
    }
    const message = data as Record<string, unknown>;

    return message.source === 'yak-panel-frame' && (message.type === 'close' || (message.type === 'thread' && typeof message.threadId === 'string'));
}
