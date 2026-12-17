/** Where one request sits, measured from the top edge of the conversation's visible area. */
export type RequestPosition = { top: number; bottom: number };

/** How far below the top edge a request still counts as the one being read: about the height of the pinned card. */
export const READING_LINE_PIXELS = 80;

/**
 * The request whose answer the reader is looking at, when it has scrolled out of view: the last request that starts
 * above the reading line, once all of it is above the top edge. Null while that request is still partly visible, or
 * when the reader is above the first request. Positions come in thread order.
 */
export function pinnedRequest(positions: RequestPosition[]): number | null {
    let index: number | null = null;

    positions.forEach((position, at) => {
        if (position.top < READING_LINE_PIXELS) {
            index = at;
        }
    });

    return index !== null && positions[index].bottom <= 0 ? index : null;
}

/** Whether a message body takes part: retries, memory notices, the pick behind a decision and the cards that are not words a person typed stay out. */
export function isPinnableRequest(message: { isRetry: boolean; sandboxMemory?: unknown; review?: unknown; answeredQuestions?: unknown; noteSet?: unknown; email?: unknown; decision?: { role: string } | null; bodyHtml: string }): boolean {
    if (message.isRetry || message.sandboxMemory || message.review || message.answeredQuestions || message.noteSet || message.email) {
        return false;
    }

    if (message.decision?.role === 'pick' || message.decision?.role === 'mix') {
        return false;
    }

    return message.bodyHtml.replace(/<[^>]*>/g, '').trim() !== '';
}
