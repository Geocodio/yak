import { toast } from '@geocodio/console-ui';
import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { JobFailure } from '@/components/async/JobFailure';
import { PendingAction } from '@/components/async/PendingAction';
import { refreshThreadList } from '@/lib/threadStar';
import { closeThread, deleteThread, giveBackClosingThread, releaseThreadRow } from '@/lib/threadLifecycle';
import { holdChannel } from '@/components/async/useLiveProps';
import { getEcho } from '@/threads/realtime/echo';
import { pollWhileVisible } from '@/threads/realtime/pollWhileVisible';
import { WAITING_POLL_MS } from '@/components/async/asyncState';
import { blackHoleOf, openBlackHole } from './threadBlackHole';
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
 * A close the person confirmed on the thread's own page leaves by itself once its black hole has played
 * ({@see closeThread}), whether or not the close is done. A close that finished while the page was loaded again plays
 * the black hole whole and goes on to the parent or home. A close that stays on the page (the thread was closed from
 * elsewhere) just says so. A person who went to another page meanwhile is not pulled back.
 */
async function leaveClosedThread(threadId: string, result: Record<string, unknown> | null): Promise<void> {
    const redirectTo = redirectOf(result);

    if (redirectTo === null) {
        blackHoleOf(threadId)?.restore();
        toast.success('Thread closed.');
        releaseThreadRow(threadId);
        refreshThreadList();

        return;
    }

    if (blackHoleOf(threadId) !== null) {
        return;
    }

    const blackHole = openBlackHole(threadId);
    const hasFallenIn = await blackHole.finish();
    toast.success('Thread closed.');

    if (!hasFallenIn || blackHole.hasLeft()) {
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
        const release = holdChannel(channel);

        return () => {
            stopPolling();
            subscription.stopListening('.remote.changed', reload);
            release();
        };
    }, [isPending, userId]);
}

/** The strip under the thread header while the thread closes or deletes in the background, and the reason when either fails. */
export function ThreadLifecycleStrip({ threadId, parentThreadId = null }: { threadId: string; parentThreadId?: string | null }) {
    const closeRun = useThreadRun(RUN_KIND.close);
    const deleteRun = useThreadRun(deleteRunKind(threadId));

    useRunOutcome(closeRun, (run) => void leaveClosedThread(threadId, run.result));
    useRunFailure(closeRun, () => giveBackClosingThread(threadId));
    // A black hole or a held row of this thread never outlives its page.
    useEffect(() => () => {
        blackHoleOf(threadId)?.release();
        releaseThreadRow(threadId);
    }, [threadId]);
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
                <JobFailure title="Could not close the thread" message={closeRun.message ?? 'The thread is still open.'} onRetry={() => closeThread(threadId, parentThreadId)} />
            </div>
        );
    }

    return null;
}
