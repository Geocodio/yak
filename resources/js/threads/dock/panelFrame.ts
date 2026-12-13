/** The query that makes a thread page draw itself for the frame of the side panel: no sidebar, no rail, a compact header. */
export const PANEL_FRAME_QUERY = 'panel=1';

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

/** True when an Inertia page url asks for the frame layout. */
export function isPanelFrameUrl(url: string): boolean {
    const query = url.split('#')[0].split('?')[1] ?? '';

    return new URLSearchParams(query).get('panel') === '1';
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
