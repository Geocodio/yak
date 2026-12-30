import { EVENTS_PER_PAGE, fetchEventsAfter } from './catchUp.ts';
import { rememberFeed, startingFeed } from './feedCache.ts';
import { reduceFeed } from './feedReducer.ts';

type EventPage = Awaited<ReturnType<typeof fetchEventsAfter>>;

/** The pages of history that load ahead right now, by thread. */
const loading = new Map<string, { after: number; page: Promise<EventPage | null> }>();

/**
 * Loads one page of the history of a thread that may open next, so a short conversation shows with the page. A long
 * thread loads the rest once it is open. A load that fails is dropped: the open page asks again.
 */
export function loadFeedAhead(threadId: string): void {
    if (loading.has(threadId)) {
        return;
    }
    const start = startingFeed(threadId);
    const after = start.state.lastSequence;
    const page = fetchEventsAfter(threadId, after)
        .then((result) => {
            const newest = result.events.at(-1)?.sequence ?? after;
            const feed = reduceFeed(start, { kind: 'events', events: result.events, latestSequence: newest });
            // `latestSequence` also counts events that are never stored, so a page with room left is the last one.
            const hasMore = result.events.length >= EVENTS_PER_PAGE && newest < result.latestSequence;
            // Only a whole history counts as live: the page shows its placeholder until the rest is there.
            rememberFeed(threadId, hasMore ? feed : reduceFeed(feed, { kind: 'connection', connection: 'live' }));

            return result;
        })
        .catch(() => null)
        .finally(() => loading.delete(threadId));
    loading.set(threadId, { after, page });
}

/** The events after `after`, and before `before` when it is given. A page of them that still loads ahead is waited for, not asked for again. */
export async function fetchOpenThreadEvents(threadId: string, after: number, before?: number): Promise<EventPage> {
    const ahead = loading.get(threadId);
    const page = ahead?.after === after ? await ahead.page : null;

    // The answer may be older than the live connection of the page, so it never counts as the last page.
    return page !== null && page.events.length > 0 ? { events: page.events, latestSequence: Infinity } : fetchEventsAfter(threadId, after, before);
}
