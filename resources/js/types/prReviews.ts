import type { FindingsData } from '@/types/tasks';

export type PrReviewCommentRow = {
    id: number;
    repoSlug: string | null;
    prNumber: number | null;
    prUrl: string | null;
    filePath: string;
    lineNumber: number;
    severity: 'must_fix' | 'should_fix' | 'consider' | string;
    category: string;
    thumbsUp: number;
    thumbsDown: number;
    /** Why people gave a thumbs down in Yak, by label. */
    downReasons: { label: string; count: number }[];
};

export type PrReviewCommentPage = {
    data: PrReviewCommentRow[];
    current_page: number;
    last_page: number;
};

export type PrReviewStats = {
    reviews: number;
    suggestions: number;
    thumbsUpRate: number;
    mostDownvotedCategory: string | null;
};

export type PrReviewerStat = {
    login: string;
    total: number;
    up: number;
    down: number;
};

export type PrReviewFilterOptions = {
    repos: string[];
    categories: string[];
    reviewers: string[];
};

export type PrReviewFilters = {
    repo: string[];
    severity: string[];
    category: string[];
    scope: string[];
    reviewer: string[];
    reactions: boolean;
    sort: string;
    dir: 'asc' | 'desc';
    tab: 'all' | 'by_reviewer' | 'suggestions';
    options: PrReviewFilterOptions;
};

export type PrReviewForPrSummary = {
    repoSlug: string;
    repositoryId: number | null;
    number: number;
    title: string;
    url: string;
};

export type PrReviewRunStatus = 'queued' | 'reviewing' | 'reviewed' | 'failed' | 'cancelled';

export type PipelineNodeState = 'waiting' | 'running' | 'done' | 'failed' | 'skipped';

export type PrReviewPipelineRun = {
    id: string;
    run: number;
    state: PipelineNodeState;
    steps: number | null;
    stepLimit: number;
    startedAt: string | null;
    finishedAt: string | null;
    candidates: number | null;
};

export type PrReviewPipelineSpecialist = {
    name: string;
    model: string;
    state: PipelineNodeState;
    reason: string | null;
    runs: PrReviewPipelineRun[];
};

export type PrReviewPipelineCandidate = {
    n: number;
    severity: string;
    file: string;
    line: number | null;
    claim: string;
    outcome: string | null;
    state: PipelineNodeState;
};

/** Mirrors the `Pipeline` shape documented in `App\Http\Resources\PrReviewPipelineData`. */
export type PrReviewPipeline = {
    state: 'queued' | 'running' | 'done' | 'failed';
    first: { state: PipelineNodeState; model: string | null; steps: number | null; costUsd: number | null; startedAt: string | null; finishedAt: string | null };
    decision: { state: PipelineNodeState; result: 'yes' | 'not_needed' | 'off' | 'failed' | null; reasons: string[] };
    postFirst: { state: PipelineNodeState; at: string | null; event: string | null };
    lead: { state: PipelineNodeState; model: string | null; steps: number | null; stepLimit: number; costUsd: number | null; startedAt: string | null; finishedAt: string | null; failure: string | null; held: { account: string; percent: number | null; until: string } | null };
    specialists: PrReviewPipelineSpecialist[];
    merge: { state: PipelineNodeState; candidates: number | null };
    prove: { state: PipelineNodeState; total: number | null; done: number; current: number | null; candidates: PrReviewPipelineCandidate[] };
    postDeep: { state: PipelineNodeState; at: string | null; event: string | null };
    check: { state: PipelineNodeState; conclusion: string | null; title: string | null };
};

/** One review run of a pull request; mirrors the shape documented in `App\Http\Resources\PrReviewRunData`. */
export type PrReviewRun = {
    id: string;
    status: PrReviewRunStatus;
    scope: 'full' | 'incremental' | string;
    startedAt: string;
    commit: string | null;
    model: string | null;
    stepCount: number;
    durationSeconds: number;
    costUsd: number;
    verdict: string | null;
    counts: { mustFix: number; shouldFix: number; consider: number };
    resolvedCount: number;
    findings: FindingsData;
    error: string | null;
    errorIsTruncated: boolean;
    /** The whole reason, sent only when `error` is cut. */
    errorDetails: string | null;
    canRerun: boolean;
    logUrl: string;
    isLive: boolean;
    latestActivity: string | null;
    pipeline: PrReviewPipeline | null;
};

export type PrReviewPullRequest = {
    repository: string;
    author: string | null;
    state: 'open' | 'closed' | 'merged';
    branch: string | null;
    preview: { status: string; statusLabel: string; tone: string; hostname: string; url: string } | null;
    runCount: number;
    failedCount: number;
    totalCostUsd: number;
    helpfulCount: number;
    notHelpfulCount: number;
    thread: { id: string; title: string } | null;
    source: { key: string; label: string; reference: string | null; url: string } | null;
};

/** Mirrors the shape documented on PrReviewInProgressData. */
export type PrReviewInProgressRow = {
    id: string;
    status: 'queued' | 'running';
    prNumber: number;
    title: string;
    repoSlug: string;
    startedAt: string | null;
    createdAt: string;
    url: string;
};

/** What an admin sees on the Suggestions tab; mirrors `App\Http\Resources\ReviewTuningData`. */
export type ReviewTuningMetrics = { downRate: number | null; votes: number; misses: number };

export type ReviewTuningSuggestion = {
    id: number;
    /** `global` or a repository slug. */
    scope: string;
    kind: 'prompt' | 'deep_review' | 'path_excludes' | 'tier';
    title: string;
    why: string;
    /** The ids the suggestion rests on, such as `finding:40`. */
    evidence: string[];
    diff: { label: string; before: string | null; after: string | null }[];
    promptSlug: string | null;
    canPrefillPrompt: boolean;
    /** The change is a rule in the `.yak/AGENTS.md` of the scope's repository, added or removed in a pull request. */
    repositoryRule: 'add' | 'remove' | null;
    /** The pull request also puts the agent instructions saved in Yak in the repository. */
    copiesInstructions: boolean;
    isLockedByFile: boolean;
    undoes: string | null;
    pullRequest: { status: 'pending' | 'done' | 'failed'; message: string | null; url: string | null } | null;
};

export type ReviewTuningAppliedRow = {
    id: number;
    scope: string;
    kind: ReviewTuningSuggestion['kind'];
    title: string;
    appliedAt: string;
    appliedBy: string | null;
    state: string;
    before: ReviewTuningMetrics | null;
    after: ReviewTuningMetrics | null;
    pullRequestUrl: string | null;
    verdict: 'helping' | 'worse' | 'measuring';
};

export type ReviewTuning = { suggestions: ReviewTuningSuggestion[]; applied: ReviewTuningAppliedRow[] };
