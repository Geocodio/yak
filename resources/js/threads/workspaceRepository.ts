import type { ThreadData } from '@/types/threads';

/** The slug of the hidden repository that threads without a repository work in. */
export const WORKSPACE_SLUG = 'workspace';

/** What a thread holds in place of a slug while it waits for a person to pick its repository. */
const UNKNOWN_REPOSITORY = 'unknown';

/** True when the slug names a repository that a person knows, and not a stand-in for none. */
export function isRepositorySlug(slug: string): boolean {
    return slug !== '' && slug !== WORKSPACE_SLUG && slug !== UNKNOWN_REPOSITORY;
}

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

/** The repositories of a thread that has none to change: it started without one, and every one that joined is only read. Empty for any other thread. */
export function readOnlyRepositories(thread: Pick<ThreadData, 'repo' | 'repositories'>): string[] {
    const joined = thread.repo === WORKSPACE_SLUG ? thread.repositories.filter((repository) => repository.role !== 'primary') : [];

    return joined.every((repository) => repository.role === 'context') ? joined.map((repository) => repository.repo) : [];
}
