import { toast } from '@geocodio/console-ui';
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { blackHoleOf, openBlackHole } from '@/components/threads/actions/threadBlackHole';
import { listedThreadIds, nextThreadAfter } from '@/lib/nextThread';
import { refreshThreadList } from '@/lib/threadStar';
import { home } from '@/routes';
import { close, destroy, show } from '@/routes/threads';

/** The wording of the close and delete confirmations, shared by the thread header and the command palette. */
export function closeThreadConfirm(subThreadCount: number, openPullRequests = 0): { title: string; body: string; confirmLabel: string } {
    const pullRequests = openPullRequests === 0 ? '' : ` ${openPullRequests === 1 ? '1 pull request is' : `${openPullRequests} pull requests are`} still open. ${openPullRequests === 1 ? 'It stays open and its branch stays' : 'They stay open and their branches stay'} on GitHub.`;

    return {
        title: 'Close this thread?',
        body: `Its sandbox is destroyed${subThreadCount > 0 ? ` and its ${subThreadCount} ${subThreadCount === 1 ? 'sub-thread closes' : 'sub-threads close'} too` : ''}.${pullRequests} You can still read it, and open it again later.`,
        confirmLabel: 'Close thread',
    };
}

export const DELETE_THREAD_CONFIRM = {
    title: 'Delete this thread?',
    body: 'Messages, files and sub-threads are removed for good. The branch and any pull request on GitHub stay.',
    confirmLabel: 'Delete thread',
};

/** Threads that close from their own page. The sidebar keeps their rows until the close animation has folded them away. */
const heldRows = new Set<string>();
const heldTimers = new Map<string, number>();
/** A close that never reports back does not keep its row forever: a run silent this long reads as failed. */
const HOLD_LIMIT_MS = 150_000;

export function heldThreadRows(): ReadonlySet<string> {
    return heldRows;
}

function holdThreadRow(threadId: string): void {
    heldRows.add(threadId);
    window.clearTimeout(heldTimers.get(threadId));
    heldTimers.set(threadId, window.setTimeout(() => giveBackClosingThread(threadId), HOLD_LIMIT_MS));
}

/** Threads the person left because a merge closes them. The sidebar leaves their rows out while the close runs. */
const hiddenRows = new Set<string>();

export function hiddenThreadRows(): ReadonlySet<string> {
    return hiddenRows;
}

function hideThreadRow(threadId: string): void {
    hiddenRows.add(threadId);
    // A close that never comes gives the row back.
    window.setTimeout(() => {
        hiddenRows.delete(threadId);
        refreshThreadList();
    }, HOLD_LIMIT_MS);
    refreshThreadList();
}

/**
 * Leaves a thread that a merge closes, at once: its row goes from the sidebar and the next thread opens, while the
 * close saves the work and stops the sandbox in the background.
 */
export function leaveEndedThread(threadId: string, parentThreadId: string | null): void {
    const destination = threadAfterLeaving(threadId, parentThreadId);
    hideThreadRow(threadId);
    router.visit(destination);
}

/** Lets the sidebar drop the row of a closed thread, and asks it to read the list again. Does nothing for a row not held. */
export function releaseThreadRow(threadId: string): void {
    window.clearTimeout(heldTimers.get(threadId));
    heldTimers.delete(threadId);

    if (heldRows.delete(threadId)) {
        refreshThreadList();
    }
}

/** A close from the thread's own page that did not go through: the page comes back out of the black hole, and the row may go. */
export function giveBackClosingThread(threadId: string): void {
    blackHoleOf(threadId)?.restore();
    releaseThreadRow(threadId);
}

/**
 * Where a person goes when the thread they are reading ends: the main thread of a sub-thread, else the thread below it
 * in the sidebar (or above it), else home. Read before its row starts to fold away.
 */
export function threadAfterLeaving(threadId: string, parentThreadId: string | null): string {
    if (parentThreadId !== null) {
        return show.url(parentThreadId);
    }

    const next = nextThreadAfter(listedThreadIds(), threadId);

    return next === null ? home.url() : show.url(next);
}

/** Whether the close the server just started already failed: then the page stays to say why. */
function closeFailedAt(page: Page): boolean {
    const runs = (page.props as { actionRuns?: Record<string, { status?: string } | undefined> | unknown[] }).actionRuns;

    return !Array.isArray(runs) && runs?.['thread.close']?.status === 'failed';
}

/**
 * Closes a thread. From the thread's own page the black hole opens at once, before the server has answered, and plays
 * once. As soon as it has and the server has queued the close, the person goes on to the next thread: saving the work
 * and stopping the sandbox carry on in the background. The thread's row in the sidebar is held until the animation has
 * folded it away. When the close does not even start, the page comes back.
 */
export function closeThread(threadId: string, parentThreadId: string | null = null): void {
    const giveBack = () => giveBackClosingThread(threadId);

    if (!window.location.pathname.includes(threadId)) {
        router.post(close.url(threadId), {}, { preserveScroll: true, onFinish: refreshThreadList, onError: giveBack, onHttpException: giveBack, onNetworkError: giveBack });

        return;
    }

    const destination = threadAfterLeaving(threadId, parentThreadId);
    holdThreadRow(threadId);
    const blackHole = openBlackHole(threadId);
    let hasStarted = (_: boolean) => {};
    const started = new Promise<boolean>((resolve) => {
        hasStarted = resolve;
    });
    const fail = () => {
        hasStarted(false);
        giveBack();
    };

    router.post(close.url(threadId), {}, {
        preserveScroll: true,
        onSuccess: (page) => hasStarted(!closeFailedAt(page)),
        onFinish: () => hasStarted(false),
        onError: fail,
        onHttpException: fail,
        onNetworkError: fail,
    });

    void Promise.all([started, blackHole.finish()]).then(([isStarted, hasFallenIn]) => {
        if (!isStarted || !hasFallenIn || blackHole.hasLeft()) {
            if (blackHole.hasLeft()) {
                releaseThreadRow(threadId);
            }

            return;
        }

        toast.success('Thread closed.');
        router.visit(destination, {
            onFinish: () => {
                releaseThreadRow(threadId);
                blackHole.release();
            },
        });
    });
}

export function deleteThread(threadId: string): void {
    router.delete(destroy.url(threadId), { onFinish: refreshThreadList });
}
