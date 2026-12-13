import { router } from '@inertiajs/react';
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

export function closeThread(threadId: string): void {
    router.post(close.url(threadId), {}, { preserveScroll: true, onFinish: refreshThreadList });
}

export function deleteThread(threadId: string): void {
    router.delete(destroy.url(threadId), { onFinish: refreshThreadList });
}
