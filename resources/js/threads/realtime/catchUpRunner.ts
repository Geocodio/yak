import type { ThreadEventEnvelope } from '../../types/thread-events';
import { EVENTS_PER_PAGE } from './catchUp.ts';

type CatchUpResult = { events: ThreadEventEnvelope[]; latestSequence: number };

/**
 * Whether the poll timer must fetch over HTTP: until the first catch-up lands, after a failed one,
 * and for as long as the socket is not connected (a network that blocks websockets still passes HTTP).
 */
export function needsHttpCatchUp(feed: { hasCaughtUp: boolean; lastCatchUpFailed: boolean; socketState: string }): boolean {
    return !feed.hasCaughtUp || feed.lastCatchUpFailed || feed.socketState !== 'connected';
}

export type LinkState = { kind: 'ok' | 'reconnecting' | 'offline'; since: number | null };

/** A socket that is still connecting right after page load is normal; past this it counts as down. */
const SOCKET_GRACE_MS = 5000;

/**
 * What the person should be told: `offline` when requests fail, `reconnecting` when only the live socket is down
 * (events then arrive through the HTTP poll, a few seconds late).
 */
export function linkKind(feed: { lastCatchUpFailed: boolean; isBrowserOnline: boolean; hasSocket: boolean; socketDownForMs: number }): LinkState['kind'] {
    if (feed.lastCatchUpFailed || !feed.isBrowserOnline) {
        return 'offline';
    }

    return feed.hasSocket && feed.socketDownForMs >= SOCKET_GRACE_MS ? 'reconnecting' : 'ok';
}

/** How many requests load a long history at once. */
const PARALLEL_RANGES = 6;

/** Serializes catch-ups: a request that arrives mid-flight schedules exactly one more run once the current one succeeds. */
export function createCatchUpRunner(options: {
    fetchAfter: (after: number, before?: number) => Promise<CatchUpResult>;
    getLastSequence: () => number;
    onResult: (result: CatchUpResult) => void;
    onStatus: (status: 'catching-up' | 'live' | 'offline') => void;
}): { request(): Promise<void> } {
    let inFlight: Promise<void> | null = null;
    let rerunRequested = false;
    // The newest event handed over. `getLastSequence` can trail it: the page counts an event once it has drawn it.
    let delivered = 0;

    // A response holds one page of events. The feed only advances to the newest event it received, never to
    // `latestSequence`: that would skip every event on the pages not fetched yet, and any event the server
    // counted but has not delivered yet (a live event with that sequence would then be dropped as old).
    // The page draws a whole history once, so all pages are handed over together. When a request fails, what came before
    // it is handed over, and the next run goes on from there.
    const fetchAllPages = async (): Promise<void> => {
        const events: ThreadEventEnvelope[] = [];
        let after = Math.max(options.getLastSequence(), delivered);
        const deliver = (): void => {
            delivered = after;
            options.onResult({ events, latestSequence: after });
        };

        try {
            for (let isSplit = false; ; ) {
                const result = await options.fetchAfter(after);
                events.push(...result.events);
                after = result.events.at(-1)?.sequence ?? after;

                if (result.events.length === 0 || after >= result.latestSequence) {
                    break;
                }

                // A page loaded ahead of a click does not say how much follows it, and a page with room left is nearly the last.
                if (!isSplit && Number.isFinite(result.latestSequence) && result.events.length >= EVENTS_PER_PAGE) {
                    isSplit = true;
                    const { events: more, error } = await fetchRanges(after, result.latestSequence);
                    // One by one: `push(...more)` passes each event as an argument, and a very long history has too many.
                    more.forEach((event) => events.push(event));
                    after = more.at(-1)?.sequence ?? after;

                    if (error !== null) {
                        throw error;
                    }

                    if (after >= result.latestSequence) {
                        break;
                    }
                }
            }
        } catch (error) {
            if (events.length > 0) {
                deliver();
            }

            throw error;
        }

        deliver();
    };

    /** Loads everything after `after` up to `latest` in ranges side by side. Events after a failed request are left out, so none is ever skipped. */
    const fetchRanges = async (after: number, latest: number): Promise<{ events: ThreadEventEnvelope[]; error: unknown }> => {
        const size = Math.max(EVENTS_PER_PAGE, Math.ceil((latest - after) / PARALLEL_RANGES));
        const starts = Array.from({ length: Math.ceil((latest - after) / size) }, (_, index) => after + index * size);
        const ranges = await Promise.all(starts.map(async (start) => {
            const before = Math.min(start + size, latest) + 1;
            const events: ThreadEventEnvelope[] = [];

            try {
                for (let from = start, hasMore = true; hasMore; from = events.at(-1)?.sequence ?? from) {
                    const page = await options.fetchAfter(from, before);
                    // A server of the previous release does not know `before`.
                    const wanted = page.events.filter((event) => event.sequence < before);
                    events.push(...wanted);
                    hasMore = wanted.length >= EVENTS_PER_PAGE && wanted[wanted.length - 1].sequence < before - 1;
                }

                return { events, error: null };
            } catch (error) {
                return { events, error };
            }
        }));
        const failedAt = ranges.findIndex((range) => range.error !== null);
        const usable = failedAt === -1 ? ranges : ranges.slice(0, failedAt + 1);

        return { events: usable.flatMap((range) => range.events), error: failedAt === -1 ? null : ranges[failedAt].error };
    };

    const run = async (): Promise<void> => {
        do {
            rerunRequested = false;
            options.onStatus('catching-up');

            try {
                await fetchAllPages();
                options.onStatus('live');
            } catch {
                options.onStatus('offline');

                return;
            }
        } while (rerunRequested);
    };

    return {
        request(): Promise<void> {
            if (inFlight) {
                rerunRequested = true;

                return inFlight;
            }

            inFlight = run().finally(() => {
                inFlight = null;
            });

            return inFlight;
        },
    };
}
