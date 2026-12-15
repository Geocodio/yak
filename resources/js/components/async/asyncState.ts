import type { ActionRun, Fetched } from '@/types/async';

/** A pending action says "Still working" after this long. */
export const STILL_WORKING_AFTER_MS = 20_000;

/** Cached data younger than this shows no "refreshing" hint. */
export const REFRESHING_HINT_AFTER_MS = 30_000;

/** Fallback poll interval while something is loading, refreshing or pending. */
export const WAITING_POLL_MS = 15_000;

export type FetchedView = 'skeleton' | 'content' | 'refreshing' | 'stale-unreachable' | 'empty-unreachable';

export function fetchedView<T>(fetched: Fetched<T>, now: number = Date.now()): FetchedView {
    switch (fetched.state) {
        case 'loading':
            return 'skeleton';
        case 'unreachable':
            return fetched.data === null ? 'empty-unreachable' : 'stale-unreachable';
        case 'refreshing':
            return fetched.updatedAt !== null && now - new Date(fetched.updatedAt).getTime() < REFRESHING_HINT_AFTER_MS ? 'content' : 'refreshing';
        default:
            return 'content';
    }
}

/** True while a page should keep polling as a fallback for the live event. */
export function isWaitingOn(fetched: ReadonlyArray<Fetched<unknown>>, runs: ReadonlyArray<ActionRun | null | undefined> = []): boolean {
    return fetched.some((one) => one.state !== 'ready') || runs.some((run) => run?.status === 'pending');
}

export function isStillWorking(run: Pick<ActionRun, 'status' | 'startedAt'>, now: number = Date.now()): boolean {
    return run.status === 'pending' && now - new Date(run.startedAt).getTime() >= STILL_WORKING_AFTER_MS;
}
