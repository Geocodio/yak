import { useEffect } from 'react';
import { show } from '@/routes/threads/stack';
import type { StackData } from '@/types/stack';
import type { ThreadData } from '@/types/threads';
import { getEcho } from '../../realtime/echo';
import { useJson } from '../useJson';

const POLL_MILLISECONDS = 10_000;

/**
 * The stack of a thread. Reloads when the thread's activity moves, and polls while the page is visible. The page of a
 * sub-thread also listens to the main thread, which hears every change of the family, so its tabs say what the board says.
 */
export function useStack(thread: ThreadData, isEnabled = true): { stack: StackData | null; isLoading: boolean; error: string | null; reload: () => void } {
    const { data, isLoading, error, reload } = useJson<StackData>(show.url(thread.id), isEnabled);

    useEffect(() => {
        reload();
    }, [thread.lastActivityAt, thread.runnerState, reload]);

    useEffect(() => {
        const interval = setInterval(() => {
            if (isEnabled && document.visibilityState === 'visible') {
                reload();
            }
        }, POLL_MILLISECONDS);

        return () => clearInterval(interval);
    }, [reload, isEnabled]);

    useEffect(() => {
        const echo = isEnabled && thread.parentThreadId !== null ? getEcho() : null;
        const channel = `thread.${thread.parentThreadId}`;
        echo?.private(channel).listen('.thread.event', ({ type }: { type: string }) => type === 'thread' && reload());

        return () => echo?.leave(channel);
    }, [thread.parentThreadId, isEnabled, reload]);

    return { stack: data, isLoading, error, reload };
}
