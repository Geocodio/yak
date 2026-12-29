import { router } from '@inertiajs/react';
import { useCallback, useState } from 'react';
import type { ActionRun } from '@/types/async';
import { sendReviewRequest } from './reviewRequest';

export type FollowedRun = {
    start: (route: { url: string; method: string }, body: Record<string, unknown>) => void;
    isPending: boolean;
    /** Set only for a run that this page started, never for one of an earlier visit. */
    done: ActionRun | null;
    failure: string | null;
};

/** Starts a job of the review and follows it: the page brings the newest run of its kind in `run`. */
export function useFollowedRun(run: ActionRun | undefined): FollowedRun {
    const [started, setStarted] = useState<{ id: number | null } | null>(null);
    const [refusal, setRefusal] = useState<string | null>(null);
    const own = started !== null && started.id !== null && run?.id === started.id ? run : null;

    return {
        start: useCallback((route, body) => {
            setRefusal(null);
            setStarted({ id: null });
            sendReviewRequest<ActionRun>(route, body)
                .then(({ id }) => {
                    setStarted({ id });
                    router.reload({ only: ['actionRuns', 'pull', 'draft'] });
                })
                .catch((error: Error) => {
                    setStarted(null);
                    setRefusal(error.message);
                });
        }, []),
        isPending: started !== null && (own === null || own.status === 'pending'),
        done: own?.status === 'done' ? own : null,
        failure: refusal ?? (own?.status === 'failed' ? (own.message ?? 'It did not work. Try again.') : null),
    };
}
