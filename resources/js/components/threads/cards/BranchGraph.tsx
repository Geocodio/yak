import type { SyncState } from './ciCard';

const BASE_COMMITS = [40, 55, 70, 85, 100, 115];

/** The branch of the thread beside its base branch, whose line runs into the branch as a sync merges it. */
export function BranchGraph({ state, behindBy }: { state: Exclude<SyncState, null>; behindBy: number | null }) {
    const isSynced = state === 'synced';
    const isConflict = state === 'conflict' || state === 'resolving';
    // After the sync nothing is missing any more, and the drawing keeps its commits.
    const commits = isSynced ? BASE_COMMITS : BASE_COMMITS.slice(-Math.max(1, behindBy ?? BASE_COMMITS.length));

    return (
        <svg className="shrink-0 max-sm:hidden" width="140" height="42" viewBox="0 0 140 42" fill="none" strokeWidth="2" aria-hidden="true" data-testid="ci-branch-graph">
            <path d="M4 9h132" className="stroke-accent" opacity=".45" />
            <path d={`M14 9c8 0 6 22 18 22h${isSynced ? 96 : 60}`} className="stroke-muted" />
            <circle cx="14" cy="9" r="3" className="fill-muted" />
            {commits.map((x) => <circle key={x} cx={x} cy="9" r="3" className="fill-accent" />)}
            <circle cx="48" cy="31" r="3" className="fill-muted" />
            <circle cx="70" cy="31" r="3" className="fill-muted" />
            <circle cx="92" cy="31" r="3.5" className="fill-fail" />
            {isConflict && <path d="M115 13v9M111 22l8 8M119 22l-8 8" className="stroke-fail" />}
            {(state === 'syncing' || isSynced) && <path d="M115 12c0 14 4 19 13 19" pathLength="1" className={`stroke-accent ${isSynced ? 'ci-merge-done' : 'ci-merge-running'}`} />}
            {isSynced && <circle cx="128" cy="31" r="4" className="ci-merge-commit fill-accent" />}
        </svg>
    );
}
