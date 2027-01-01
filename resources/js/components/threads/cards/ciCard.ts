import type { ActionRun } from '@/types/async';
import type { ThreadCiChecks } from '@/types/threads';

/** Where the sync row of the CI card stands; null shows no row. */
export type SyncState = 'behind' | 'syncing' | 'synced' | 'conflict' | 'resolving' | 'failed' | null;

type SyncFacts = Pick<ThreadCiChecks, 'checks' | 'behindBy' | 'isSynced' | 'canRerun' | 'sharedWithDefaultBranch' | 'fix' | 'conflictFix'>;

/** Whether CI ran since the sync failed: the branch may have moved on, so that failure says nothing about it any more. */
function hasNewerCi({ checks }: Pick<ThreadCiChecks, 'checks'>, finishedAt: string | null): boolean {
    return finishedAt !== null && checks.some(({ startedAt }) => startedAt !== null && Date.parse(startedAt) > Date.parse(finishedAt));
}

export function syncState(checks: SyncFacts, run: Pick<ActionRun, 'status' | 'result' | 'finishedAt'> | null): SyncState {
    if (run?.status === 'pending') {
        return 'syncing';
    }
    if (checks.isSynced) {
        return 'synced';
    }
    // The base branch is red too, or the fix is under way elsewhere: a sync cannot turn CI green.
    if (!checks.canRerun || checks.sharedWithDefaultBranch || checks.fix !== null || checks.behindBy === null || checks.behindBy === 0) {
        return null;
    }
    if (checks.conflictFix?.isUnderWay) {
        return 'resolving';
    }
    if (run?.status === 'failed' && !hasNewerCi(checks, run.finishedAt)) {
        return run.result?.reason === 'ci_sync_conflict' ? 'conflict' : 'failed';
    }

    return 'behind';
}

export function commitsBehind(count: number, baseBranch: string): string {
    return `${count} ${count === 1 ? 'commit' : 'commits'} behind ${baseBranch}`;
}

/** What the failures of this change mean, for a card whose failures do not all happen on the default branch too. */
export function causeOf({ checks, defaultBranch, baseBranch, behindBy }: Pick<ThreadCiChecks, 'checks' | 'defaultBranch' | 'baseBranch' | 'behindBy'>): string {
    const failing = checks.filter((check) => check.status === 'failed');
    const passes = failing.length === 1 ? 'It passes' : 'They pass';

    if (failing.some((check) => check.alsoFailsOnDefaultBranch === null)) {
        return `Yak could not compare ${failing.length === 1 ? 'it' : 'these'} with ${defaultBranch}.`;
    }
    if (failing.some((check) => check.alsoFailsOnDefaultBranch)) {
        return `Some of these also fail on ${defaultBranch}. The others fail only here.`;
    }
    if (behindBy === null) {
        return `${passes} on ${defaultBranch}.`;
    }

    return behindBy === 0
        ? `${passes} on ${defaultBranch}, and the branch is up to date with ${baseBranch}. So this change caused ${failing.length === 1 ? 'it' : 'them'}.`
        : defaultBranch === baseBranch ? `${passes} on ${defaultBranch}, which has newer commits than this branch.` : `${passes} on ${defaultBranch}. This branch misses newer commits of ${baseBranch}.`;
}
