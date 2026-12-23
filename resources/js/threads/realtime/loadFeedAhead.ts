import { fetchEventsAfter } from './catchUp.ts';
import { createCatchUpRunner } from './catchUpRunner.ts';
import { rememberFeed, startingFeed } from './feedCache.ts';
import { reduceFeed } from './feedReducer.ts';

/** A press right after a hover asks for the same history again; the one that is loading serves both. */
const loading = new Set<string>();

/** Loads the history of a thread that is about to open, so its conversation shows with the page. A load that fails is dropped: the open page asks again. */
export function loadFeedAhead(threadId: string): void {
    if (loading.has(threadId)) {
        return;
    }
    loading.add(threadId);
    let feed = startingFeed(threadId);

    void createCatchUpRunner({
        fetchAfter: (after) => fetchEventsAfter(threadId, after),
        getLastSequence: () => feed.state.lastSequence,
        onResult: (result) => {
            feed = reduceFeed(feed, { kind: 'events', ...result });
        },
        onStatus: (connection) => {
            feed = reduceFeed(feed, { kind: 'connection', connection });
            if (connection === 'live') {
                rememberFeed(threadId, feed);
            }
        },
    }).request().finally(() => loading.delete(threadId));
}
