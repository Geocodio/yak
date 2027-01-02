import { csrfToken } from '@/lib/csrfToken';
import { fix } from '@/routes/threads/pull-requests';

/** Asks Yak to fix the merge conflicts or the failed CI of a pull request. Throws with the reason when the server refuses. */
export async function askToFix(threadId: string, rowId: number): Promise<void> {
    const response = await fetch(fix.url({ thread: threadId, repository: rowId }), {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken() },
    });

    if (!response.ok) {
        const failure = (await response.json().catch(() => null)) as { message?: string } | null;

        throw new Error(failure?.message ?? 'Try again in a moment.');
    }
}
