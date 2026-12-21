import { initialFeed, type ThreadEventFeed } from './feedReducer.ts';

/** Feeds of the threads opened in this tab, oldest visit first. A few large threads hold thousands of events, so only the latest few stay. */
const feeds = new Map<string, ThreadEventFeed>();
const KEPT_THREADS = 8;

/** Keeps a thread's caught-up feed, so a later visit shows it at once and only fetches what came after. */
export function rememberFeed(threadId: string, feed: ThreadEventFeed): void {
    feeds.delete(threadId);
    feeds.set(threadId, feed);

    if (feeds.size > KEPT_THREADS) {
        feeds.delete(feeds.keys().next().value as string);
    }
}

/** The feed a thread opens with: what this tab last saw of it, or an empty one that still has to catch up. */
export function startingFeed(threadId: string): ThreadEventFeed {
    return feeds.get(threadId) ?? initialFeed();
}
