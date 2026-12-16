import { useEffect } from 'react';
import type { ThreadData } from '@/types/threads';
import type { ThreadDiffSummary } from '@/types/thread-changes';
import { diff as childDiff } from '@/routes/threads/stack/children';
import { prefetchJson, useJson } from '../useJson';

const POLL_MILLISECONDS = 15_000;

/** Files past this many start collapsed so a large change does not fetch every diff at once. */
export const OPEN_BY_DEFAULT = 4;

export function patchUrl(threadId: string, fileId: number): string {
    return `/threads/${threadId}/diff/files/${fileId}`;
}

export const DIFF_UPDATED_EVENT = 'yak:diff-updated';

/** Tells every open reader of a thread's diff that a fresh capture was stored. */
export function announceDiffUpdated(threadId: string): void {
    window.dispatchEvent(new CustomEvent(DIFF_UPDATED_EVENT, { detail: threadId }));
}

/**
 * The stored diff of a thread. Reloads when the thread's activity or runner
 * state moves, when a `diff.updated` event announces a fresh capture (it lands
 * after the turn ends), and polls while a turn runs.
 */
export function useThreadDiff(thread: ThreadData, childId: string | null = null, isEnabled = true): { diff: ThreadDiffSummary | null; isLoading: boolean; isRefreshing: boolean; error: string | null; reload: () => void } {
    const { data, isLoading, isRefreshing, error, reload } = useJson<{ diff: ThreadDiffSummary | null }>(childId === null ? `/threads/${thread.id}/diff` : childDiff.url({ thread: thread.id, child: childId }), isEnabled);

    useEffect(() => {
        reload();
    }, [thread.lastActivityAt, thread.runnerState, reload]);

    useEffect(() => {
        const onUpdated = (event: Event) => {
            if ((event as CustomEvent<string>).detail === thread.id) {
                reload();
            }
        };
        window.addEventListener(DIFF_UPDATED_EVENT, onUpdated);
        return () => window.removeEventListener(DIFF_UPDATED_EVENT, onUpdated);
    }, [thread.id, reload]);

    useEffect(() => {
        if (thread.runnerState !== 'busy') {
            return;
        }
        const interval = setInterval(reload, POLL_MILLISECONDS);
        return () => clearInterval(interval);
    }, [thread.runnerState, reload]);

    const diff = data?.diff ?? null;
    const diffThreadId = childId ?? thread.id;

    // The first open files' patches load with the diff, so their cards open with code.
    useEffect(() => {
        diff?.files
            .filter((file) => !file.isBinary && !file.isTooLarge)
            .slice(0, OPEN_BY_DEFAULT)
            .forEach((file) => void prefetchJson(patchUrl(diffThreadId, file.id)));
    }, [diff, diffThreadId]);

    return { diff, isLoading, isRefreshing, error, reload };
}
