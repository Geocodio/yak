import { toast } from '@geocodio/console-ui';
import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { JobFailure } from '@/components/async/JobFailure';
import { PendingAction } from '@/components/async/PendingAction';
import { refreshThreadList } from '@/lib/threadStar';
import { closeThread, deleteThread, releaseThreadRow } from '@/lib/threadLifecycle';
import { getEcho } from '@/threads/realtime/echo';
import { pollWhileVisible } from '@/threads/realtime/pollWhileVisible';
import { WAITING_POLL_MS } from '@/components/async/asyncState';
import { swallowThread } from './threadBlackHole';
import { RUN_KIND, deleteRunKind, useRunFailure, useRunOutcome, useThreadRun } from './threadActionRuns';

/** Where a finished close or delete sends the person: the run's own target, or nowhere when they were reading something else. */
function redirectOf(result: Record<string, unknown> | null): string | null {
    const redirectTo = result?.redirectTo;

    return typeof redirectTo === 'string' && redirectTo !== '' ? redirectTo : null;
}

function goTo(result: Record<string, unknown> | null): void {
    const redirectTo = redirectOf(result);

    if (redirectTo !== null) {
        router.visit(redirectTo);
    }
}

/**
 * A close the person started from the thread's own page ends with the page falling into a black hole of contour
 * rings before it leaves for the parent or home. A close that stays on the page (the thread was closed from
 * elsewhere) just says so. When the person goes somewhere else while the black hole plays, it stops, the page shows
 * again, and the close does not pull them back.
 */
async function leaveClosedThread(threadId: string, result: Record<string, unknown> | null): Promise<void> {
    const redirectTo = redirectOf(result);

    if (redirectTo === null) {
        toast.success('Thread closed.');
        releaseThreadRow(threadId);
        refreshThreadList();

        return;
    }

    const blackHole = swallowThread(threadId);
    let hasLeft = false;
    const startedOn = window.location.pathname + window.location.search;
    // Leaving is a visit to another page. A reload of this page's props (a poll, a live event), a prefetch of a link,
    // a request in the background or a form sent from here is not.
    const stopWatching = router.on('start', (event) => {
        const { url, method, prefetch, async } = event.detail.visit;

        if (method === 'get' && !prefetch && !async && url.pathname + url.search !== startedOn) {
            hasLeft = true;
            blackHole.release();
        }
    });

    await blackHole.done;
    stopWatching();
    toast.success('Thread closed.');

    if (hasLeft) {
        releaseThreadRow(threadId);

        return;
    }

    // The row was held in the sidebar for the animation; once the next page is on screen the list may drop it.
    router.visit(redirectTo, {
        onFinish: () => {
            releaseThreadRow(threadId);
            blackHole.release();
        },
    });
}

/**
 * While a delete runs, the person's own channel is watched. Reloading after the thread is gone is safe: the server
 * answers a deleted thread with a redirect home that carries the delete's outcome, so the page never loops on a 404.
 */
function useDeleteWatcher(isPending: boolean): void {
    const userId = usePage<{ auth?: { user?: { id: number } | null } }>().props.auth?.user?.id;

    useEffect(() => {
        const echo = getEcho();

        if (!isPending) {
            return undefined;
        }

        const reload = () => router.reload({ only: ['actionRuns'] });
        // The poll is the fallback for a socket that never connects.
        const stopPolling = pollWhileVisible(reload, { intervalMs: WAITING_POLL_MS });

        if (userId === undefined || echo === null) {
            return stopPolling;
        }

        const channel = `user.${userId}`;
        const subscription = echo.private(channel).listen('.remote.changed', reload);

        return () => {
            stopPolling();
            subscription.stopListening('.remote.changed');
            echo.leave(channel);
        };
    }, [isPending, userId]);
}

/** The strip under the thread header while the thread closes or deletes in the background, and the reason when either fails. */
export function ThreadLifecycleStrip({ threadId }: { threadId: string }) {
    const closeRun = useThreadRun(RUN_KIND.close);
    const deleteRun = useThreadRun(deleteRunKind(threadId));

    useRunOutcome(closeRun, (run) => void leaveClosedThread(threadId, run.result));
    useRunFailure(closeRun, () => releaseThreadRow(threadId));
    // A row held for a close of this thread never outlives its page.
    useEffect(() => () => releaseThreadRow(threadId), [threadId]);
    useRunOutcome(deleteRun, (run) => goTo(run.result));
    useDeleteWatcher(deleteRun?.status === 'pending');

    if (deleteRun?.status === 'pending') {
        return (
            <div className="mt-2" data-testid="thread-deleting">
                <div className="mb-1 text-[13px] font-semibold">Deleting</div>
                <PendingAction run={deleteRun} status="Stopping the sandbox and removing the thread. It leaves your list when it is gone" />
            </div>
        );
    }

    if (closeRun?.status === 'pending') {
        return (
            <div className="mt-2" data-testid="thread-closing">
                <div className="mb-1 text-[13px] font-semibold">Closing</div>
                <PendingAction run={closeRun} status="Saving work and stopping the sandbox. Composer and thread actions are paused" />
            </div>
        );
    }

    if (deleteRun?.status === 'failed') {
        return (
            <div className="mt-2">
                <JobFailure title="Could not delete the thread" message={deleteRun.message} onRetry={() => deleteThread(threadId)} />
            </div>
        );
    }

    if (closeRun?.status === 'failed') {
        return (
            <div className="mt-2">
                <JobFailure title="Could not close the thread" message={closeRun.message ?? 'The thread is still open.'} onRetry={() => closeThread(threadId)} />
            </div>
        );
    }

    return null;
}
