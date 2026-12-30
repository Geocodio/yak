/** Where one request sits, measured from the top edge of the conversation's visible area. */
export type RequestPosition = { top: number; bottom: number };

/** How far below the top edge a request still counts as the one being read: the pinned line and some room under it. */
export const READING_LINE_PIXELS = 80;

/** A conversation shorter than this, such as a phone with its keyboard open, has no room to give up to the line. */
export const MIN_VIEW_PIXELS = 240;

/**
 * The request whose answer the reader is looking at, when it has scrolled out of view: the last request that starts
 * above the reading line, once all of it is above the top edge. Null while that request is still partly visible, when
 * the reader is above the first request, or when the visible part of the conversation is too short to cover. Positions
 * come in thread order.
 */
export function pinnedRequest(positions: RequestPosition[], viewHeight: number = Infinity): number | null {
    if (viewHeight < MIN_VIEW_PIXELS) {
        return null;
    }

    let index: number | null = null;

    positions.forEach((position, at) => {
        if (position.top < READING_LINE_PIXELS) {
            index = at;
        }
    });

    return index !== null && positions[index].bottom <= 0 ? index : null;
}

type Message = { isRetry: boolean; sandboxMemory?: unknown; review?: unknown; answeredQuestions?: unknown; noteSet?: unknown; email?: unknown; intent?: string | null; authorName?: string | null; author?: { id?: number | null } | null; decision?: { role: string } | null; bodyHtml: string };

/** Whether Yak started this turn by itself, such as a recording or a round of fixes. A message that Yak wrote for a person carries that person. */
const isYaksOwn = (message: Pick<Message, 'authorName' | 'author'>): boolean => message.authorName === 'Yak' && (message.author?.id ?? null) === null;

/** Whether a message is something a person asked: retries, memory notices, turns Yak started, the answer to a held step, the pick behind a decision and the cards that are not words a person typed stay out. */
export function isPinnableRequest(message: Message): boolean {
    if (message.isRetry || message.sandboxMemory || message.review || message.answeredQuestions || message.noteSet || message.email || message.intent === 'held_step' || isYaksOwn(message)) {
        return false;
    }

    if (message.decision?.role === 'pick' || message.decision?.role === 'mix') {
        return false;
    }

    return message.bodyHtml.replace(/<[^>]*>/g, '').trim() !== '';
}

/** Whether a message starts new work without being pinned itself: review feedback, a note set or an email. The replies after it answer it, so the request before is no longer the one they answer. */
export function endsPinnedRequest(message: Pick<Message, 'isRetry' | 'review' | 'noteSet' | 'email'>): boolean {
    return !message.isRetry && Boolean(message.review || message.noteSet || message.email);
}
