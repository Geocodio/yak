import { usePage } from '@inertiajs/react';
import { refreshThreadList } from '@/lib/threadStar';
import { useRouterAction } from '@/lib/useRouterAction';
import { make, update } from '@/routes/threads/project';
import type { ThreadProject } from '@/types/projects';
import type { SharedProps } from '@/types/shared';

/** The project part of the thread page. */
export function useThreadProjectData(): ThreadProject | null {
    return usePage<SharedProps & { project?: ThreadProject }>().props.project ?? null;
}

/** Moves the thread between projects. The server gets the project that the person saw, so it can refuse when somebody was faster. */
export function useMoveThread(threadId: string, seen: string | null) {
    const { run, pendingKey } = useRouterAction();
    const options = { onSuccess: refreshThreadList };

    return {
        isMoving: pendingKey !== null,
        moveTo: (project: string | null) => run('move', 'put', update.url(threadId), { project, seen }, options),
        moveToLinear: (project: string) => run('move', 'put', update.url(threadId), { linear_project: project, seen }, options),
        makeProject: (name: string, onRefused: (error: string) => void) => run('make', 'post', make.url(threadId), { name }, { ...options, onError: (errors) => onRefused(Object.values(errors)[0] ?? 'Could not make the project. Try again.') }),
    };
}
