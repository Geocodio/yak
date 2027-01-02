import { useEffect } from 'react';

const THREAD_CHANGED_EVENT = 'yak:thread-changed';

/** Tells panels that fetch their own data that the server published a change of the thread or its sub-threads. */
export function announceThreadChanged(threadId: string): void {
    window.dispatchEvent(new CustomEvent(THREAD_CHANGED_EVENT, { detail: threadId }));
}

/** Calls `onChanged` after every published change of the thread. The feed catches up over HTTP while the socket is down, so no poll is needed beside it. */
export function useThreadChanged(threadId: string, onChanged: () => void): void {
    useEffect(() => {
        const listener = (event: Event) => {
            if ((event as CustomEvent<string>).detail === threadId) {
                onChanged();
            }
        };
        window.addEventListener(THREAD_CHANGED_EVENT, listener);

        return () => window.removeEventListener(THREAD_CHANGED_EVENT, listener);
    }, [threadId, onChanged]);
}
