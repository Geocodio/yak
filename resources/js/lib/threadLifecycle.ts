import { router } from '@inertiajs/react';
import { blackHoleOf, openBlackHole } from '@/components/threads/actions/threadBlackHole';
import { refreshThreadList } from '@/lib/threadStar';
import { close, destroy } from '@/routes/threads';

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
 * Closes a thread. From the thread's own page the black hole opens at once, before the server has answered, and the
 * thread's row in the sidebar is held until the animation has played: the server answers with a list that no longer
 * has it well before that. When the close does not even start, the page comes back.
 */
export function closeThread(threadId: string): void {
    if (window.location.pathname.includes(threadId)) {
        holdThreadRow(threadId);
        openBlackHole(threadId);
    }

    const giveBack = () => giveBackClosingThread(threadId);
    router.post(close.url(threadId), {}, { preserveScroll: true, onFinish: refreshThreadList, onError: giveBack, onHttpException: giveBack, onNetworkError: giveBack });
}

export function deleteThread(threadId: string): void {
    router.delete(destroy.url(threadId), { onFinish: refreshThreadList });
}
