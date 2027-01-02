import { usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import type { ActionRun } from '@/types/async';

/** The run kinds the thread page starts, matching the `kind` the server gives each run. */
export const RUN_KIND = {
    rerunChecks: 'ci.rerun',
    syncBranch: 'ci.sync-branch',
    checkUsageLimit: 'thread.check-usage-limit',
    switchAccount: 'thread.switch-account',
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
    resetSettings: 'settings.reset',
    acceptSettings: 'settings.accept',
    rebuildElsewhere: 'thread.rebuild-elsewhere',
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

/** Runs whose outcome was reported in this tab, so a page that mounts again never repeats a toast or a redirect. */
const reported = new Set<number>();

/**
 * Calls `onEnd` once when a run of this page ends with `status`: one it saw pending, or the one it just started (the
 * server flashes its id), which may already be over when the page loads again. A run that was already over when the
 * page loaded says nothing, so a reload never repeats a toast or a redirect.
 */
function useRunEnd(run: ActionRun | null, status: 'done' | 'failed', onEnd: (run: ActionRun) => void): void {
    const startedRunId = usePage<{ flash?: { startedRunId?: number } }>().props.flash?.startedRunId;
    const seenPending = useRef<number | null>(null);
    const handler = useRef(onEnd);
    handler.current = onEnd;

    useEffect(() => {
        if (run === null) {
            return;
        }

        if (run.status === 'pending') {
            seenPending.current = run.id;
        } else if (run.status === status && (seenPending.current === run.id || startedRunId === run.id) && !reported.has(run.id)) {
            seenPending.current = null;
            reported.add(run.id);
            handler.current(run);
        }
    }, [run, status, startedRunId]);
}

/** Calls `onDone` once when a run of this page finishes. */
export function useRunOutcome(run: ActionRun | null, onDone: (run: ActionRun) => void): void {
    useRunEnd(run, 'done', onDone);
}

/** Calls `onFailed` once when a run of this page fails. A failure already on the page at load stays quiet here. */
export function useRunFailure(run: ActionRun | null, onFailed: (run: ActionRun) => void): void {
    useRunEnd(run, 'failed', onFailed);
}
