import { fetchJsonWithRetry } from '../../lib/fetchJsonWithRetry.ts';
import type { ThreadEventEnvelope } from '../../types/thread-events';

/** A stalled link holds a request open without failing it; past this the request counts as failed and is retried. */
const REQUEST_TIMEOUT_MS = 15000;

/** The most events in one answer, which is also the most that the server allows. */
export const EVENTS_PER_PAGE = 500;

function getJson<T>(url: string, fetchImpl: typeof fetch): Promise<T> {
    // A request dropped on the way (a flaky link, a reset connection) is retried before the feed reports it as failed.
    return fetchJsonWithRetry<T>(url, { signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS), fetcher: fetchImpl });
}

/** Events after `after`, and before `before` when it is given (the Redis window when it covers the request, else stored entries only). */
export function fetchEventsAfter(
    threadId: string,
    after: number,
    before?: number,
    fetchImpl: typeof fetch = fetch,
): Promise<{ events: ThreadEventEnvelope[]; latestSequence: number }> {
    return getJson(`/threads/${threadId}/events?after=${after}&limit=${EVENTS_PER_PAGE}${before === undefined ? '' : `&before=${before}`}`, fetchImpl);
}

/** The full stored event behind a broadcast pointer. */
export function fetchEvent(threadId: string, sequence: number, fetchImpl: typeof fetch = fetch): Promise<ThreadEventEnvelope> {
    return getJson(`/threads/${threadId}/events/${sequence}`, fetchImpl);
}
