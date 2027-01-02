import { useEffect } from 'react';
import { show } from '@/routes/threads/stack';
import type { StackData } from '@/types/stack';
import type { ThreadData } from '@/types/threads';
import { getEcho } from '../../realtime/echo';
import { pollWhileVisible } from '../../realtime/pollWhileVisible';
import { useThreadChanged } from '../../realtime/threadChanged';
import { useJson } from '../useJson';

const SOCKET_DOWN_POLL_MILLISECONDS = 10_000;

/**
 * The stack of a thread. Reloads when the thread changes. The page of a sub-thread also listens to the main thread,
 * which hears every change of the family, so its tabs say what the board says. Its own feed does not carry those
 * events, so it polls while the socket is down and reads once when the socket is back.
 */
export function useStack(thread: ThreadData, isEnabled = true): { stack: StackData | null; isLoading: boolean; error: string | null; reload: () => void } {
    const { data, isLoading, error, reload } = useJson<StackData>(show.url(thread.id), isEnabled);

    useEffect(() => {
        reload();
    }, [thread.lastActivityAt, thread.runnerState, reload]);

    useThreadChanged(thread.id, reload);

    useEffect(() => {
        if (!isEnabled || thread.parentThreadId === null) {
            return undefined;
        }

        const echo = getEcho();
        // A working sub-thread reports its step every few seconds; only another state changes the tabs.
        const states = new Map<string, string>();
        const onEvent = ({ type, data: child }: { type: string; data: { childThreadId: string; state: string } }) => {
            const hasNewState = type === 'child' && states.get(child.childThreadId) !== child.state;

            if (hasNewState) {
                states.set(child.childThreadId, child.state);
            }

            if (type === 'thread' || hasNewState) {
                reload();
            }
        };
        const channel = `thread.${thread.parentThreadId}`;
        echo?.private(channel)
            .listen('.pusher:subscription_succeeded', reload)
            .listen('.thread.event', onEvent);
        const stopPolling = pollWhileVisible(() => {
            if (echo?.connector.pusher.connection.state !== 'connected') {
                reload();
            }
        }, { intervalMs: SOCKET_DOWN_POLL_MILLISECONDS });

        return () => {
            stopPolling();
            echo?.leave(channel);
        };
    }, [thread.parentThreadId, isEnabled, reload]);

    return { stack: data, isLoading, error, reload };
}
