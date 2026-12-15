import { usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import type { ActionRun } from '@/types/async';

/** The run kinds the thread page starts, matching the `kind` the server gives each run. */
export const RUN_KIND = {
    rerunChecks: 'ci.rerun',
    openPullRequest: 'pull-request.open',
    retry: 'task.retry',
    requestReview: 'task.request-review',
    close: 'thread.close',
    approve: 'co-owner.approve',
    requestChanges: 'co-owner.request-changes',
    reject: 'co-owner.reject',
    withdraw: 'co-owner.withdraw',
    tag: 'early-warning.tag',
    decline: 'early-warning.decline',
} as const;

export function deleteRunKind(publicId: string): string {
    return `thread.delete.${publicId}`;
}

/** The latest run of each kind started on this thread, as the server sends them. */
export function useThreadRuns(): Record<string, ActionRun> {
    const { actionRuns } = usePage<{ actionRuns?: Record<string, ActionRun> | ActionRun[] }>().props;

    return Array.isArray(actionRuns) || actionRuns === undefined ? {} : actionRuns;
}

export function useThreadRun(kind: string): ActionRun | null {
    return useThreadRuns()[kind] ?? null;
}

/**
 * Calls `onDone` once when a run this page saw pending finishes. A run that was already done when the page loaded
 * says nothing, so a reload never repeats a toast or a redirect.
 */
export function useRunOutcome(run: ActionRun | null, onDone: (run: ActionRun) => void): void {
    const seenPending = useRef<number | null>(null);
    const handler = useRef(onDone);
    handler.current = onDone;

    useEffect(() => {
        if (run === null) {
            return;
        }

        if (run.status === 'pending') {
            seenPending.current = run.id;
        } else if (run.status === 'done' && seenPending.current === run.id) {
            seenPending.current = null;
            handler.current(run);
        }
    }, [run]);
}

/** Calls `onFailed` once for each run this page saw pending that then failed. A failure already on the page at load stays quiet here. */
export function useRunFailure(run: ActionRun | null, onFailed: (run: ActionRun) => void): void {
    const seenPending = useRef<number | null>(null);
    const handler = useRef(onFailed);
    handler.current = onFailed;

    useEffect(() => {
        if (run === null) {
            return;
        }

        if (run.status === 'pending') {
            seenPending.current = run.id;
        } else if (run.status === 'failed' && seenPending.current === run.id) {
            seenPending.current = null;
            handler.current(run);
        }
    }, [run]);
}
