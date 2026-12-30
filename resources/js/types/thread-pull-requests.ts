import type { ReviewStatus } from '@/threads/reviewStatus';
import type { ActionRun } from '@/types/async';

export type PullRequestCheck = {
    name: string;
    state: string;
    durationSeconds: number | null;
    excerpt: string | null;
};

export type MergeMethod = 'squash' | 'merge' | 'rebase';

export type PullRequestActionKind = 'merge' | 'draft' | 'ready' | 'update-branch' | 'request-review';

export type MergeBlocker = {
    kind: 'failing_check' | 'conflicts' | 'behind' | 'missing_approval' | 'draft' | 'other';
    label: string;
    detail: string;
    fix: 'ask_yak' | 'update_branch' | 'request_review' | null;
};

/** The result of a merge run (`PullRequestMerger::attempt`). */
export type MergeResult = {
    outcome: 'merged' | 'head_moved' | 'blocked' | 'refused' | 'needs_token';
    rowId: number;
    number: number | null;
    method: MergeMethod | null;
    branchDeleted: boolean;
    headSha: string | null;
    reason: string | null;
    blockers: MergeBlocker[];
    canBypass: boolean;
    canMergeAnyway: boolean;
    bypassRole: string | null;
    url: string | null;
    /** The merge ends the thread: its close is queued, and the page leaves it at once. */
    closesThread?: boolean;
};

/** The result of a merge all run (`MergeAllPullRequestsJob`). */
export type MergeAllResult = {
    outcome: 'merged' | 'stopped' | 'needs_token';
    merged: { rowId: number; number: number | null; repo: string; method: MergeMethod | null; branchDeleted: boolean }[];
    stoppedAt: { rowId: number; number: number | null; repo: string; result: MergeResult } | null;
    closesThread?: boolean;
};

export type PullRequestActionRun<Result = Record<string, unknown>> = Omit<ActionRun, 'result'> & { result: Result | null; startedBy: { name: string; isYou: boolean } | null };

export type PullRequestMergeFacts = {
    branch: string | null;
    isDraft: boolean;
    headSha: string | null;
    mergeableState: string | null;
    hasConflicts: boolean;
    requiredChecks: { passed: number; total: number } | null;
    optionalFailures: string[];
    yakReview: { status: 'running' | 'none' };
    /** Where Yak's review loop stands; null once the pull request is merged or closed. */
    reviewStatus: ReviewStatus | null;
    approval: { approvedBy: string[]; changesRequestedBy: string[]; requestedReviewers: string[]; isReviewedByYou: boolean; canMarkReviewed: boolean; isOwn: boolean; isAskedOfYou: boolean; /** The author's self-review: of the newest commit, of an older one, or none. */ selfReview: 'current' | 'older' | 'none' };
    merge: { isMergeable: boolean; position: number | null; methods: { method: MergeMethod; label: string; isAllowed: boolean }[] | null; defaultMethod: MergeMethod | null; deletesBranchOnMerge: boolean };
    /** `[]` when none ran lately: read by key. */
    actionRuns: { merge?: PullRequestActionRun<MergeResult>; draft?: PullRequestActionRun; ready?: PullRequestActionRun; 'update-branch'?: PullRequestActionRun; 'request-review'?: PullRequestActionRun } | [];
};

/** Why an armed merge stopped or ended. `comment`, `review` and `commit` pause it; the rest of the stops hold it. */
export type ArmedMergeReason = 'comment' | 'review' | 'commit' | 'check_failed' | 'changes_requested' | 'conflicts' | 'behind' | 'draft' | 'approval_needed' | 'blocked' | 'merged' | 'by_person' | 'replaced' | 'closed' | 'merged_elsewhere' | 'expired' | 'ready' | 'needs_token' | 'refused';

/** A merge Yak makes as a person once the checks pass (`ArmedMergeData`). `detail` depends on `reason`. */
export type ArmedMerge = {
    id: number;
    /** 0 when no thread holds the pull request. */
    rowId: number;
    repo: string;
    number: number | null;
    url: string | null;
    state: 'armed' | 'paused' | 'held' | 'merged' | 'cancelled' | 'failed';
    reason: ArmedMergeReason | null;
    detail: {
        author?: string;
        excerpt?: string;
        url?: string | null;
        reviewState?: string | null;
        count?: number;
        fromSha?: string;
        toSha?: string | null;
        checks?: string[];
        by?: string[];
        sha?: string;
        branchDeleted?: boolean;
        message?: string;
        approvals?: string[];
        required?: number | null;
        blockers?: string[];
    } | null;
    method: MergeMethod | null;
    methodLabel: string;
    headSha: string | null;
    waitsForPush: boolean;
    tellsOnly: boolean;
    /** Whether the merge keeps the thread open; null when the person did not say. */
    keepsOpen: boolean | null;
    source: 'menu' | 'thread';
    /** Whether the pull request is not one of the thread that asked. Events saved by an older release leave it out. */
    isOutside?: boolean;
    armedBy: { id: number; name: string };
    armedAt: string;
    resolvedAt: string | null;
    resolvedBy: string | null;
};

export type PullRequestRow = {
    rowId: number;
    repo: string;
    repoInitials: string;
    role: string;
    number: number | null;
    url: string;
    title: string;
    titleHtml: string;
    state: 'open' | 'merged' | 'closed';
    closedAt: string | null;
    ci: { status: string; passedChecks: number; totalChecks: number; checks: PullRequestCheck[] } | null;
    hasUnansweredChecks: boolean;
    mergeAfter: { repo: string; number: number | null; reason: string | null } | null;
    siblingBlock: string | null;
    siblingBlockHtml: string | null;
    canAskToFix: boolean;
    authorLogin: string | null;
    authorIsYak: boolean;
    canConnectGitHub: boolean;
    /** Whether "Merge all" takes it, and what a ready one must merge after: `#12`, or the name of a part without a pull request. `mergesAfter` holds the rows of the open ones that come before it, also when all are ready. Null once it is merged or closed. */
    mergeAll: { isIncluded: boolean; waitsFor: string | null; mergesAfter: number[] } | null;
    /** The merge that waits for checks or for a person, when one is open. */
    armedMerge: ArmedMerge | null;
} & PullRequestMergeFacts;

export type RepositoryWithoutPullRequest = {
    repo: string;
    role: string;
    reason: 'context' | 'unchanged' | 'pending';
    note: string;
};

export type ThreadPullRequestsData = {
    state: 'none' | 'waiting_for_ci' | 'blocked' | 'no_answer' | 'ready' | 'partial' | 'done';
    banner: { title: string; body: string; tone: 'info' | 'danger' | 'success' };
    openCount: number;
    totalCount: number;
    canDrive: boolean;
    hasGitHubToken: boolean;
    connectGitHubUrl: string;
    reviewerOptions: { login: string; name: string; avatarUrl: string | null }[];
    mergeAllRun: PullRequestActionRun<MergeAllResult> | null;
    /** What decides whether a merge closes the thread: what Claude says is still to do, and the work besides these pull requests that holds it open. */
    afterMerge: { remainingWork: string | null; staysOpenBecause: string | null; /** Open pull requests of the family that are not in this list, because each merges in its own sub-thread. */ otherOpenPullRequests: number };
    pullRequests: PullRequestRow[];
    withoutPullRequest: RepositoryWithoutPullRequest[];
    expectations: string[];
};
