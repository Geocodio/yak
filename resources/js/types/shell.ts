import type { BoardRowState, PullRequestLink } from './redesign';

export type ThreadListFilter = 'mine' | 'yak' | 'everyone' | 'closed' | 'review';

export type ThreadSource = { key: string; label: string; reference: string | null; url: string | null };
export type ThreadStarter = { key: string; name: string; avatarUrl: string | null };
export type ThreadListFacets = {
    sources: { key: string; label: string; count: number }[];
    starters: { key: string; name: string; avatarUrl: string | null; count: number }[];
    repos: { key: string; count: number; workingCount: number }[];
};

/** A saved tab and filter combination of the sidebar. A shared view shows for everyone, and anyone can change it. */
export type ThreadListView = {
    id: number;
    name: string;
    filter: ThreadListFilter;
    sources: string[];
    starters: string[];
    repos: string[];
    isShared: boolean;
    isMine: boolean;
    ownerName: string;
    isHidden: boolean;
};

export type ThreadReviewSummary = {
    state: 'back_to_you' | 'not_reviewed' | 'with_yak' | 'approved';
    pullRequests: { repo: string; number: number; url: string; isDraft: boolean; mergeableState: string | null; ciStatus: string | null; approvedByViewer: boolean }[];
    blockedLabel: 'Conflicts' | 'CI failing' | 'No answer from CI' | null;
    isCiPassing: boolean;
    hasNewCommitsSinceApproval: boolean;
    otherApprovals: number;
};

export type ThreadListRow = {
    id: string;
    title: string;
    repo: string;
    step: string | null;
    status: 'running' | 'blocked' | 'paused' | 'stopped' | 'closed' | 'waiting_for_repository';
    /** The thread waits for a free sandbox or for its turn on an account, and goes on by itself. Absent from an older server. */
    isQueued?: boolean;
    needsYouReason: 'question' | 'blocked' | 'co_owner' | 'early_warning' | 'repository_question' | 'access_request' | 'connection' | 'choice' | 'plan' | 'public_text' | null;
    needsYouLabel: string | null;
    needsYouDetail: string | null;
    isUnread: boolean;
    source: ThreadSource;
    starter: ThreadStarter;
    isPrivate: boolean;
    isShared: boolean;
    /** The thread works under the limits of a public repo. */
    isPublic: boolean;
    isUnattended: boolean;
    isStarred: boolean;
    canDelete: boolean;
    ownerInitials: string | null;
    lastActivityAt: string | null;
    group: 'today' | 'this_week' | 'older';
    children: ThreadListRow[];
    /** The pull requests of the thread and, on a main thread, of its sub-threads, in merge order. */
    pullRequests: PullRequestLink[];
    /** The latest task failed; it needs the viewer only when `needsYouReason` says so. */
    isFailed: boolean;
    /** How many threads of the same title this row stands for. */
    failureCount: number;
    /** Sub-thread rows only, and absent from an older server: the short name of its part of the work. */
    name?: string;
    /** Sub-thread rows only: what a person must read before the text reaches the sub-thread; absent from an older server. */
    reviewKind?: 'brief' | 'message' | null;
    /** Sub-thread rows only, and absent from an older server. */
    state?: BoardRowState;
    /** What `state` means for this viewer, such as "Asks Jane". */
    stateText?: string;
    stackState?: 'closed' | 'failed' | 'done' | 'queued' | 'starting' | 'working' | 'waiting';
    takenOver?: boolean;
    canClose?: boolean;
    review?: ThreadReviewSummary;
};

export type NeedsYouTaskItem = {
    type: 'task';
    taskId: string;
    title: string;
    needsYouReason: 'question' | 'co_owner';
    needsYouLabel: string;
    isPrivate: boolean;
    lastActivityAt: string;
};

export type ThreadListData = {
    starred: ThreadListRow[];
    needsYou: ThreadListRow[];
    threads: ThreadListRow[];
    needsYouCount: number;
    reviewCount: number;
    review?: {
        needsGitHubLink: boolean;
        backToYou: ThreadListRow[];
        notReviewed: ThreadListRow[];
        withYak: ThreadListRow[];
        approved: ThreadListRow[];
    };
    hasAnyThreads: boolean;
    facets: ThreadListFacets;
    views: ThreadListView[];
};

export type OperationsPanelData = {
    counts: { repositories: number; deployments: number; prReviews: number; observations: number };
    deploymentsRunning: number;
    prReviewsOpen: number;
    observationsNew: number;
};
