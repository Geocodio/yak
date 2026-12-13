import type { ThreadData } from '@/types/threads';

/** The slug of the hidden repository that threads without a repository work in. */
export const WORKSPACE_SLUG = 'workspace';

/** The repository a person sees for the thread: the workspace is hidden, so the first repository that joined stands in, or null while none has. */
export function shownRepository(thread: Pick<ThreadData, 'repo' | 'repositories'>): string | null {
    if (thread.repo !== WORKSPACE_SLUG) {
        return thread.repo;
    }

    return thread.repositories.find((repository) => repository.role !== 'primary')?.repo ?? null;
}

/** True while the thread works in the hidden workspace and no repository has joined. */
export function isWithoutRepository(thread: Pick<ThreadData, 'repo' | 'repositories'>): boolean {
    return thread.repo === WORKSPACE_SLUG && shownRepository(thread) === null;
}
