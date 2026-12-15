import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { JobFailure } from '@/components/async/JobFailure';
import { PendingAction } from '@/components/async/PendingAction';
import { refreshThreadList } from '@/lib/threadStar';
import { closeThread, deleteThread } from '@/lib/threadLifecycle';
import { home } from '@/routes';
import { show } from '@/routes/threads';
import { getEcho } from '@/threads/realtime/echo';
import { RUN_KIND, deleteRunKind, useRunOutcome, useThreadRun } from './threadActionRuns';

/** Where a finished close or delete sends the person: the run's own target, or nowhere when they were reading something else. */
function goTo(result: Record<string, unknown> | null): void {
    const redirectTo = result?.redirectTo;

    if (typeof redirectTo === 'string' && redirectTo !== '') {
        router.visit(redirectTo);
    }
}

/**
 * While a delete runs, the thread page cannot reload (the thread may already be gone), so the person's own channel
 * is watched: a 404 from the thread means the delete finished, anything else shows the run's outcome.
 */
function useDeleteWatcher(threadId: string, isPending: boolean): void {
    const userId = usePage<{ auth?: { user?: { id: number } | null } }>().props.auth?.user?.id;

    useEffect(() => {
        const echo = getEcho();

        if (!isPending || userId === undefined || echo === null) {
            return undefined;
        }

        const channel = `user.${userId}`;
        const check = async () => {
            const response = await fetch(show.url(threadId), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }).catch(() => null);

            if (response?.status === 404) {
                refreshThreadList();
                router.visit(home.url());
            } else if (response !== null) {
                router.reload({ only: ['actionRuns'] });
            }
        };
        const subscription = echo.private(channel).listen('.remote.changed', () => void check());

        return () => {
            subscription.stopListening('.remote.changed');
            echo.leave(channel);
        };
    }, [threadId, isPending, userId]);
}

/** The strip under the thread header while the thread closes or deletes in the background, and the reason when either fails. */
export function ThreadLifecycleStrip({ threadId }: { threadId: string }) {
    const closeRun = useThreadRun(RUN_KIND.close);
    const deleteRun = useThreadRun(deleteRunKind(threadId));

    useRunOutcome(closeRun, (run) => {
        refreshThreadList();
        goTo(run.result);
    });
    useRunOutcome(deleteRun, (run) => goTo(run.result));
    useDeleteWatcher(threadId, deleteRun?.status === 'pending');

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
