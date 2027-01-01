import type { BoardRowState, PullRequestLink } from './redesign';
import type { ProjectRef, SidebarProjects } from './projects';
import type { ReviewGlyph } from './reviews';

export type ThreadListFilter = 'mine' | 'yak' | 'everyone' | 'closed';

/** What the sidebar groups its rows by: the state each thread has for the viewer, the day of its last activity, or where it comes from. */
export type ThreadListGrouping = 'state' | 'date' | 'repo' | 'source' | 'starter' | 'project' | 'none';

export type ThreadListOrder = 'newest' | 'activity' | 'title';

/** The parts of a sidebar row that a person can hide. The title always shows. */
export type ThreadRowDetail = 'source' | 'status' | 'repo' | 'pull_request' | 'starter' | 'time';

/** What a thread asks of the person looking at it, highest priority first. Mirrors the server's thread state rule. */
export type ViewerState = 'needs_you' | 'review_for_you' | 'ready_to_merge' | 'your_turn' | 'teleported' | 'working' | 'checks_running' | 'waiting_on_others' | 'merged' | 'closed';

/** One of the viewer's open pull requests that no Yak thread works on. */
export type UnthreadedPullRequest = { repo: string; number: number; title: string; url: string; isDraft: boolean; updatedAt: string | null };

/** What a person started a thread for, as they pick it in the new thread form. */
export type ThreadWorkType = 'change' | 'research' | 'idea';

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
    /** Null when the view keeps the grouping the person has; absent from an older server. */
    grouping?: ThreadListGrouping | null;
    /** The filters the page applies, the second level, the order and the row details. Null for a view from before they were kept. */
    options?: Record<string, unknown> | null;
};

export type ThreadListRow = {
    id: string;
    title: string;
    repo: string;
    /** The project of a main thread; absent without one, and from an older server. */
    project?: ProjectRef;
    /** Null on a sub-thread, and for setup and reviews; absent from an older server. */
    workType?: ThreadWorkType | null;
    step: string | null;
    status: 'running' | 'blocked' | 'paused' | 'stopped' | 'closed' | 'waiting_for_repository';
    /** The thread waits for a free sandbox or for its turn on an account, and goes on by itself. Absent from an older server. */
    isQueued?: boolean;
    needsYouReason: 'question' | 'blocked' | 'co_owner' | 'early_warning' | 'repository_question' | 'access_request' | 'connection' | 'choice' | 'plan' | 'held_step' | null;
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
    /** When the thread started, which holds its place in the list. Open main rows only; absent from an older server. */
    startedAt?: string | null;
    group: 'today' | 'this_week' | 'older';
    children: ThreadListRow[];
    /** The threads that were started from this idea, each a main thread of its own. Absent without any, and from an older server. */
    builds?: ThreadListRow[];
    /** The pull requests of the thread and, on a main thread, of its sub-threads, in merge order. */
    pullRequests: (PullRequestLink & { review?: ReviewGlyph | null })[];
    /** The latest task failed; it needs the viewer only when `needsYouReason` says so. */
    isFailed: boolean;
    /** The thread works, but a Yak update holds its jobs back. */
    isPausedForUpdate: boolean;
    /** How many threads of the same title this row stands for. */
    failureCount: number;
    /** Sub-thread rows only, and absent from an older server: the short name of its part of the work. */
    name?: string;
    /** Sub-thread rows only, and absent from an older server. */
    state?: BoardRowState;
    /** What `state` means for this viewer, such as "Asks Jane". */
    stateText?: string;
    stackState?: 'closed' | 'failed' | 'done' | 'queued' | 'starting' | 'working' | 'waiting';
    takenOver?: boolean;
    canClose?: boolean;
    /** The thread's state for the viewer; absent from an older server, which shows the dot instead. Not the sub-thread `state`. */
    viewerState?: ViewerState;
    /** Quiet longer than the viewer's dust setting: the row fades and shows `idleDays`. */
    isDusty?: boolean;
    idleDays?: number | null;
    /** One short line that says who and why, such as "CI passed · your review". */
    stateLine?: string | null;
    /** The person that `stateLine` names. Absent when it names nobody. */
    statePerson?: { name: string; avatarUrl: string | null };
    /** The person put the thread aside until then. Absent on any other row. */
    snoozedUntil?: string;
};

/** Where an error thread stands for the whole team. Mirrors PHP `ErrorFixSection`; one with nothing to merge has no row. */
export type ErrorFixSection = 'asks' | 'look' | 'ready' | 'working' | 'done';

/** The row of a thread that Yak started for an error. What it asks is for everybody, whoever owns it. */
export type ErrorFixRow = ThreadListRow & { section: ErrorFixSection; errorKind: 'alert' | 'check' | 'preview'; errorOwner: { name: string; isYou: boolean } | null };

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
    /** Needs you plus Review for you: what the badge counts. Absent from an older server. */
    attentionCount?: number;
    /** The person's grouping; absent from an older server, which groups by date only. */
    grouping?: ThreadListGrouping;
    /** The person's second level, order and row details, as far as they chose them. */
    arrangement?: Record<string, unknown>;
    /** Group keys the person folded, such as `state:merged` or `date:older`. */
    collapsedGroups?: string[];
    /** Mine only: threads that nobody owns and that wait for a person. Absent while there are none, and from an older server. */
    needsOwner?: ThreadListRow[];
    /** Mine only: every open error that Yak works on, for the whole team. The list does not show them: they feed the count on Observations and the alerts of the desktop app. One the viewer owns is in their own lists too. Absent while there are none, and from an older server. */
    errorFixes?: ErrorFixRow[];
    /** Mine only: threads merged within the last 24 hours. */
    merged?: ThreadListRow[];
    /** Threads the person snoozed, soonest back first. Absent while there are none, and from an older server. */
    snoozed?: ThreadListRow[];
    unthreadedPullRequests?: { state: 'fresh' | 'stale' | 'loading' | 'failed'; items: UnthreadedPullRequest[] };
    /** Absent from an older server. */
    projects?: SidebarProjects;
    hasAnyThreads: boolean;
    facets: ThreadListFacets;
    views: ThreadListView[];
};

export type OperationsPanelData = {
    counts: { repositories: number; deployments: number; prReviews: number; observations: number };
    deploymentsRunning: number;
    prReviewsOpen: number;
    observationsNew: number;
    /** Suggestions of the weekly review tuning check that wait for an answer; zero unless the person is an admin. */
    tuningSuggestions: number;
};
