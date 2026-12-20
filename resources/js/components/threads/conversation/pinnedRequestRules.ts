import { isReviewTurn } from './reviewTurns.ts';

/** Where one request sits, measured from the top edge of the conversation's visible area. */
export type RequestPosition = { top: number; bottom: number };

/** How far below the top edge a request still counts as the one being read: about the height of the pinned card. */
export const READING_LINE_PIXELS = 80;

/** A conversation shorter than this, such as a phone with its keyboard open, has no room to give up to the card. */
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

/** Whether a message body takes part: retries, memory notices, the pick behind a decision and the cards that are not words a person typed stay out. */
export function isPinnableRequest(message: { isRetry: boolean; sandboxMemory?: unknown; review?: unknown; answeredQuestions?: unknown; noteSet?: unknown; email?: unknown; intent?: string | null; text?: string; authorName?: string | null; decision?: { role: string } | null; bodyHtml: string }): boolean {
    if (message.isRetry || message.sandboxMemory || message.review || message.answeredQuestions || message.noteSet || message.email || isReviewTurn(message)) {
        return false;
    }

    if (message.decision?.role === 'pick' || message.decision?.role === 'mix') {
        return false;
    }

    return message.bodyHtml.replace(/<[^>]*>/g, '').trim() !== '';
}

/** Whether a message starts new work without being pinned itself: review feedback, a note set, an email or a review turn of Yak. The replies after it answer it, so the request before is no longer the one they answer. */
export function endsPinnedRequest(message: { isRetry: boolean; review?: unknown; noteSet?: unknown; email?: unknown; intent?: string | null; text?: string; authorName?: string | null }): boolean {
    return !message.isRetry && Boolean(message.review || message.noteSet || message.email || isReviewTurn(message));
}
