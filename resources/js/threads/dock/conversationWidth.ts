/** Widths, in pixels, of the conversation beside an open view. */
export const DEFAULT_CONVERSATION = 380;
export const MIN_CONVERSATION = 320;
export const MIN_VIEW = 400;

const STORAGE_KEY = 'yak:conversation-width';

/** Wider than any screen: a stored width above it is no width that a person chose. */
const MAX_STORED = 10_000;

/** The share of the conversation where the room is too small for both minimums: each gives way in the same measure. */
const NARROW_SHARE = MIN_CONVERSATION / (MIN_CONVERSATION + MIN_VIEW);

export type ConversationLimits = { min: number; max: number };

/** How narrow and how wide the conversation can be when it shares `room` with the open view. */
export function conversationLimits(room: number): ConversationLimits {
    const min = Math.round(Math.min(MIN_CONVERSATION, room * NARROW_SHARE));

    return { min, max: Math.max(min, Math.round(room - MIN_VIEW)) };
}

export function fitConversation(width: number, { min, max }: ConversationLimits): number {
    return Math.min(max, Math.max(min, Math.round(width)));
}

/** The same rule in CSS, so that the conversation gives way at once when the window or a column changes. `beside` is the width of the right rail in the same row. */
export function conversationWidthCss(width: number, beside: number): string {
    return `max(min(${MIN_CONVERSATION}px, ${(NARROW_SHARE * 100).toFixed(4)}%), min(${width}px, 100% - ${MIN_VIEW + beside}px))`;
}

/** The width a stored text stands for; a text that makes no sense counts as nothing stored. */
export function parseConversationWidth(stored: string | null): number {
    const width = Number(stored);

    return Number.isInteger(width) && width >= MIN_CONVERSATION && width <= MAX_STORED ? width : DEFAULT_CONVERSATION;
}

export function readConversationWidth(): number {
    try {
        return parseConversationWidth(window.localStorage.getItem(STORAGE_KEY));
    } catch {
        return DEFAULT_CONVERSATION;
    }
}

export function writeConversationWidth(width: number): void {
    try {
        window.localStorage.setItem(STORAGE_KEY, String(width));
    } catch {
        // Storage can be blocked; the width then lasts until the page closes.
    }
}
