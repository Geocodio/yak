/** What the thread page knows of the reviews of its pull requests. Mirrors the array shapes of `ThreadReviewsData`. */
export type ReviewTone = 'fail' | 'warn' | 'ok';

/** The chip a pull request button or a list row shows; `tone` is null until a review exists. */
export type ReviewGlyph = {
    tone: ReviewTone | null;
    mustFix: number;
    activity: 'running' | 'held' | 'limit' | null;
};

export type ReviewState = 'off' | 'skipped' | 'none' | 'queued' | 'reviewing' | 'deep_running' | 'deep_held' | 'reviewed' | 'stale' | 'failed' | 'deep_failed';

export type ReviewFailureKind = 'usage_limit' | 'timeout' | 'sandbox' | 'output' | 'other';

export type ReviewFailure = { kind: ReviewFailureKind; resetsAt: string | null; message: string | null };

export type ReviewTeammate = { login: string; state: 'approved' | 'changes_requested' | 'commented' | 'requested'; openThreads: number };

export type PullRequestReview = {
    pullRequest: { number: number; repo: string; url: string; headSha: string | null; title: string | null };
    isPrimary: boolean;
    state: ReviewState;
    skip: { code: string; reason: string } | null;
    round: number;
    scope: string | null;
    reviewedSha: string | null;
    isBehindHead: boolean;
    verdict: string | null;
    counts: { mustFix: number; shouldFix: number; questions: number; nits: number };
    findings: { open: number; addressed: number; total: number; notPosted: number };
    deep: { state: string; heldUntil: string | null; percent: number | null; done: number | null; total: number | null } | null;
    failure: ReviewFailure | null;
    tier: { level: 'quick' | 'careful'; reasons: { code: string; text: string }[] } | null;
    teammates: ReviewTeammate[];
    /** While Yak reviews: when the run started. */
    startedAt: string | null;
    /** While reviews are off: the repository's review settings. */
    settingsUrl: string | null;
    /** The page of this pull request's review runs and their logs. */
    runLogUrl: string;
    /** Whether the thread's own review request can run for this pull request. */
    canRequestReview: boolean;
    glyph: ReviewGlyph | null;
};

/** The signed-in person's rating of one finding. `postsToGitHub` is false when a rating can only be saved in Yak. */
export type FindingRating = {
    value: 'up' | 'down' | null;
    reason: string | null;
    note: string | null;
    github: 'pending' | 'posted' | 'failed' | 'yak_only' | null;
    postsToGitHub: boolean;
};

export type ReviewFindingLine = {
    id: number;
    severity: 'must_fix' | 'should_fix' | 'consider';
    isQuestion: boolean;
    file: string;
    line: number;
    /** One sentence; inline code keeps its backticks. */
    body: string;
    proof: 'reproduced' | 'traced' | null;
    rating: FindingRating;
};

export type ReviewEvent = {
    key: string;
    kind: 'review_posted' | 'deep_finished' | 'commits_after_review' | 'review_stopped' | 'deep_stopped';
    /** When it happened; the conversation places the entry by it. */
    at: string;
    pullRequest: { number: number; url: string };
    sha: string | null;
    isFollowUp: boolean;
    verdict: string | null;
    verdictTone: ReviewTone | null;
    summaryHtml: string;
    githubUrl: string | null;
    totalFindings: number;
    findings: ReviewFindingLine[];
    added: number;
    withdrawn: number;
    failure: ReviewFailure | null;
};

export type ThreadReviews = {
    pullRequests: PullRequestReview[];
    events: ReviewEvent[];
};
