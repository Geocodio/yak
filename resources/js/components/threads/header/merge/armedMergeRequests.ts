import { csrfToken } from '@/lib/csrfToken';
import { again, destroy as destroyOutside } from '@/routes/threads/armed-merges';
import { address, destroy, store } from '@/routes/threads/pull-requests/armed-merge';
import type { ArmedMerge, MergeMethod } from '@/types/thread-pull-requests';

async function send(url: string, method: 'POST' | 'DELETE', body: unknown): Promise<ArmedMerge> {
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrfToken() },
        body: JSON.stringify(body),
    });

    if (!response.ok) {
        const failure = (await response.json().catch(() => null)) as { message?: string } | null;

        throw new Error(failure?.message ?? 'Try again in a moment.');
    }

    return (await response.json()) as ArmedMerge;
}

/** Arms a merge of the commit the page showed; Yak merges it as the person once the checks pass, or with `tellsOnly` only says when it is ready. */
export function armMerge(threadId: string, rowId: number, headSha: string, method: MergeMethod | null, tellsOnly = false, keepsOpen: boolean | null = null): Promise<ArmedMerge> {
    return send(store.url({ thread: threadId, row: rowId }), 'POST', { head_sha: headSha, ...(method === null ? {} : { method }), tells_only: tellsOnly, ...(keepsOpen === null ? {} : { keep_open: keepsOpen }) });
}

export function cancelArmedMerge(threadId: string, rowId: number): Promise<ArmedMerge> {
    return send(destroy.url({ thread: threadId, row: rowId }), 'DELETE', {});
}

/** Asks Yak to address what stopped the merge, and arms it again for the commit Yak pushes next. */
export function addressArmedMerge(threadId: string, rowId: number): Promise<ArmedMerge> {
    return send(address.url({ thread: threadId, row: rowId }), 'POST', {});
}

/** Cancels the merge of a pull request outside the thread. */
export function cancelOutsideMerge(threadId: string, armedMergeId: number): Promise<ArmedMerge> {
    return send(destroyOutside.url({ thread: threadId, armedMerge: armedMergeId }), 'DELETE', {});
}

/** Merges a pull request outside the thread after all, at the commit the card showed. */
export function mergeOutsideAnyway(threadId: string, armedMergeId: number, headSha: string): Promise<ArmedMerge> {
    return send(again.url({ thread: threadId, armedMerge: armedMergeId }), 'POST', { head_sha: headSha });
}
