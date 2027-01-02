import { useEffect } from 'react';
import { show } from '@/routes/threads/pull-requests';
import type { ThreadPullRequestsData } from '@/types/thread-pull-requests';
import type { ThreadData } from '@/types/threads';
import { pollWhileVisible } from '../../realtime/pollWhileVisible';
import { useThreadChanged } from '../../realtime/threadChanged';
import { useJson } from '../useJson';

/** The thread's events keep the list current. Only a pull request that changes on GitHub can miss its webhook. */
const POLL_MILLISECONDS = 60_000;

/** The pull requests of a thread. Reloads when the thread changes, and once a minute while the page is visible. */
export function usePullRequests(thread: ThreadData): { data: ThreadPullRequestsData | null; isLoading: boolean; error: string | null; reload: () => void } {
    const { data, isLoading, error, reload } = useJson<ThreadPullRequestsData>(show.url(thread.id));

    useEffect(() => {
        reload();
    }, [thread.lastActivityAt, reload]);

    useThreadChanged(thread.id, reload);

    useEffect(() => pollWhileVisible(reload, { intervalMs: POLL_MILLISECONDS }), [reload]);

    return { data, isLoading, error, reload };
}
