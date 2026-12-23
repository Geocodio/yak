import { usePage } from '@inertiajs/react';
import { useUserActionRuns } from '@/components/async/useUserActionRuns';
import type { RepositoryAccess } from '@/types/repositories';
import type { SharedProps } from '@/types/shared';
import { accessView, CONNECT_RUN, type AccessView } from './accessView';

/**
 * What stands between this person and their repositories, kept live: when access arrives, the page loads the props that
 * depend on it again and the card goes away by itself.
 *
 * @param reloads the props of the page that name repositories
 */
export function useRepositoryAccess(hasRepositories: boolean, reloads: string[]): { access: RepositoryAccess | null; view: AccessView | null } {
    const { repositoryAccess, isDesktopSession, errors } = usePage<SharedProps & { errors?: { github?: string } }>().props;
    const access = repositoryAccess ?? null;
    const { runOf } = useUserActionRuns(['repositoryAccess', 'setup', ...reloads], access?.state === 'reading' || access?.state === 'unreachable' || access?.state === 'late');
    const view = accessView({ access, hasRepositories, connectRun: runOf(CONNECT_RUN), connectError: errors?.github, isDesktopSession });

    return { access, view };
}
