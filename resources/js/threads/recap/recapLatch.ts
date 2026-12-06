import type { ThreadRecap } from '../../types/threads.ts';

export type RecapLatch = { threadId: string; visit: number; recap: ThreadRecap | null };

/**
 * The recap of one visit to a thread: the first value the page gives is kept, a first null too, so the page's own
 * seen post and every later props reload neither erase the card nor open one. Another thread, or a new visit to the
 * same one (the person comes back to a tab that was hidden), takes its own value.
 */
export function nextRecapLatch(previous: RecapLatch | null, threadId: string, visit: number, recap: ThreadRecap | null): RecapLatch {
    return previous !== null && previous.threadId === threadId && previous.visit === visit ? previous : { threadId, visit, recap };
}

/** Identifies one recap, so a dismissed card stays dismissed while the page session lasts, also after Back. */
export function recapKey(threadId: string, recap: ThreadRecap): string {
    return `${threadId}:${recap.afterSequence ?? 'first'}:${recap.items.at(-1)?.sequence ?? 0}`;
}

export const dismissedRecaps = new Set<string>();
