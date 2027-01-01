import type { ActionRun } from '@/types/async';
import type { ThreadFeedback } from '@/types/feedback';
import type { ReviewStatus } from '@/threads/reviewStatus';
import type { QuestionAttachmentData } from '@/types/tasks';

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

export type ReviewTeammate = { login: string; /** The first name of a person who uses Yak, else the login. */ name: string; state: 'approved' | 'changes_requested' | 'commented' | 'requested'; openThreads: number };

export type PullRequestReview = {
    pullRequest: { number: number; repo: string; url: string; headSha: string | null; title: string | null; state: 'open' | 'merged' | 'closed'; isDraft: boolean; closedAt: string | null };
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
    /** While reviews are off: the repository's review settings; skipped as Yak's own pull request: the setting for self-review, for an admin. */
    settingsUrl: string | null;
    /** The page of this pull request's review runs and their logs. */
    runLogUrl: string;
    /** The thread's row of this pull request, for the actions that change it on GitHub. */
    rowId: number | null;
    /** Whether Yak can be asked to fix the failing checks or the conflict now. */
    canAskToFix: boolean;
    /** Whether the thread's own review request can run for this pull request. */
    canRequestReview: boolean;
    /** Whether the viewer, with write access to the repository, may review this skipped pull request once. */
    canReviewOnce: boolean;
    /** The latest "Review this PR once" run: pending, failed, or done a moment ago. */
    reviewOnce: ActionRun | null;
    /** Whether the viewer may start the held deep review now, past the usage hold. */
    canResumeDeep: boolean;
    /** The latest "Resume" run: pending, failed, or done a moment ago. */
    resumeDeep: ActionRun | null;
    glyph: ReviewGlyph | null;
    /** Where the review stands, decided by the server: the header, the bar, the tab and the GitHub check word it the same. */
    status: ReviewStatus;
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
    pullRequest: { number: number; url: string; repo: string };
    sha: string | null;
    /** Which review of the pull request it is, from 1; 0 for an event that is no review. */
    round: number;
    /** How many fixes a follow-up review confirmed. */
    confirmed: number;
    isFollowUp: boolean;
    verdict: string | null;
    verdictTone: ReviewTone | null;
    summaryHtml: string;
    githubUrl: string | null;
    totalFindings: number;
    mustFix: number;
    /** Empty for a review that a later one replaced. */
    findings: ReviewFindingLine[];
    added: number;
    withdrawn: number;
    failure: ReviewFailure | null;
};

export type ThreadReviews = {
    pullRequests: PullRequestReview[];
    events: ReviewEvent[];
    /** Addressing review feedback from the thread; absent while the thread holds no pull request. */
    address?: ReviewAddress;
    /** What the Review tab shows of each pull request, in the order of `pullRequests`; absent with them. */
    tabs?: ReviewTab[];
    /** What "Merge all" would merge now, in merge order; absent below two. `openCount` counts the ones that are not ready too. */
    mergeAll?: { numbers: number[]; openCount: number };
};

/** The one state a person reads of a review item. Mirrors `ThreadReviewTabData`. */
export type ReviewItemState = 'decide' | 'open' | 'queued' | 'fixing' | 'fixed' | 'confirmed' | 'decided' | 'left' | 'already_fine' | 'wont_fix' | 'held' | 'withdrawn';

/** One review item of the Review tab: a finding of Yak's or a teammate's request. Mirrors `ReviewTabItem`. */
export type ReviewTabItem = {
    key: string;
    findingId: number | null;
    /** The step of the open question card that asks about it. */
    stepId: string | null;
    severity: ReviewFindingLine['severity'] | null;
    category: string | null;
    isQuestion: boolean;
    source: 'yak' | 'deep' | 'teammate';
    authorLogin: string | null;
    file: string | null;
    line: number | null;
    /** One sentence; inline code keeps its backticks. */
    sentence: string;
    foundIn: { kind: 'round' | 'deep' | 'github'; round: number | null };
    state: ReviewItemState;
    /** Yak's one line of why, from its plan. */
    reason: string | null;
    sha: string | null;
    commitUrl: string | null;
    confirmedInRound: number | null;
    answer: { choices: string[]; note: string | null; byName: string } | null;
    reply: { id: number; /** The thread that holds the reply, a sub-thread's when it is that thread's pull request. */ threadId: string; body: string; status: string; error: string | null } | null;
    proof: 'reproduced' | 'traced' | null;
    rating: FindingRating | null;
    /** What a person pressed and no turn has finished yet; `option` names the other option they want. */
    request: { kind: 'fix' | 'revert' | 'option'; option: string | null; byName: string; canUndo: boolean } | null;
    /** What Yak decided by itself on this item, why, and what else it could have done. */
    choice: { label: string; reason: string; options: { label: string; description: string }[] } | null;
    /** What Yak asks about the item; `threadId` is the thread to answer in when that is not this one. */
    question: { text: string; threadId: string | null } | null;
    /** What Yak did about the problem so far, oldest first. */
    tries: ReviewTabTry[];
    /** The items of earlier reviews that raised the same problem. */
    earlierKeys: string[];
};

/** One time Yak worked on an item. Mirrors `ReviewTabTry`. */
export type ReviewTabTry = {
    round: number;
    outcome: 'fixed' | 'failed' | 'not_pushed' | 'left';
    /** What Yak changed, or why it changed nothing. */
    what: string | null;
    sha: string | null;
    commitUrl: string | null;
    /** What the next review said about the fix. */
    review: string | null;
};

/** A review round or a deep review. Mirrors `ReviewTabRound`. */
export type ReviewTabRound = {
    key: string;
    kind: 'round' | 'deep';
    number: number;
    at: string;
    sha: string | null;
    scope: string | null;
    state: 'done' | 'running' | 'held' | 'failed';
    verdict: string | null;
    summary: string;
    counts: { found: number; mustFix: number; shouldFix: number; nits: number; questions: number; confirmed: number; proved: number; withdrawn: number };
    githubUrl: string | null;
};

/** A commit Yak pushed for review items. Mirrors `ReviewTabCommit`. */
export type ReviewTabCommit = { sha: string; url: string; at: string; itemKeys: string[] };

/** Mirrors `ReviewTab` in `ThreadReviewTabData`. */
export type ReviewTab = {
    url: string;
    number: number;
    repo: string;
    items: ReviewTabItem[];
    rounds: ReviewTabRound[];
    commits: ReviewTabCommit[];
    checks: { state: 'passed' | 'failed' | 'running' | 'none'; passed: number; total: number };
    status: ReviewStatus;
    /** What people said. Absent on an older server. */
    feedback?: ThreadFeedback;
};

/** A finding a review question is about. Mirrors `AddressFinding` in `ThreadReviewAddressData`. */
export type AddressFinding = {
    id: number;
    severity: ReviewFindingLine['severity'];
    source: 'fast' | 'deep';
    isQuestion: boolean;
    file: string;
    line: number;
    proof: 'reproduced' | 'traced' | null;
    bodyHtml: string;
    pullRequest: { number: number; repo: string };
};

export type AddressStep = {
    id: string;
    /** "#214 · Export": the header, with the pull request on a thread with several. */
    label: string;
    question: string;
    /** What Yak found, in plain words. */
    found: string | null;
    /** Why it matters. */
    why: string | null;
    /** Why Yak recommends the option it marked. */
    recommendation: string | null;
    /** Yak added the step after the card first showed. */
    isNew: boolean;
    /** Set when Yak withdrew the step; the card shows the reason and takes no answer. */
    removedReason: string | null;
    multiSelect: boolean;
    /** `description` says what would happen; `example` is a short concrete result, or empty. */
    options: { label: string; example: string; description: string; recommended: boolean; attachments: QuestionAttachmentData[]; previewHtml: string | null }[];
    /** Shared files at the end of the question, as the thread's own questions show them. */
    context: QuestionAttachmentData[];
    /** Sent into the thread: locked, it takes no answer and no second send. */
    isSent: boolean;
    /** `other` is the note the person wrote under the options. */
    answer: { choices: string[]; other: string | null; byName: string; at: string } | null;
    /** The viewer's own pick and note that are not saved as the answer yet; they survive a reload and a failed send. */
    draft: { choices: string[]; other: string | null } | null;
    finding: AddressFinding | null;
};

export type AddressQuestions = { id: number; version: number; steps: AddressStep[]; canAnswer: boolean };

export type AddressItemStatus = 'queued' | 'fixing' | 'fixed' | 'held' | 'handled' | 'wont_fix' | 'skipped' | 'asking' | 'withdrawn';

export type AddressItem = {
    id: number;
    key: string;
    pullRequest: { number: number; repo: string };
    group: 'fixing' | 'handled' | 'asking' | 'teammates';
    source: 'yak' | 'deep' | 'teammate';
    authorLogin: string | null;
    severity: ReviewFindingLine['severity'] | null;
    isQuestion: boolean;
    file: string | null;
    line: number | null;
    findingId: number | null;
    summary: string;
    status: AddressItemStatus;
    why: string | null;
    sha: string | null;
    canTakeOff: boolean;
    reply: { body: string; status: 'ready' | 'posting' | 'posted' | 'failed' | ''; error: string | null; canPost: boolean } | null;
};

export type AddressPlan = {
    runId: number;
    at: string;
    isRunning: boolean;
    tier: 'quick' | 'careful' | null;
    /** Set when a pull request merged or closed before Yak finished. */
    closedNote: string | null;
    pullRequests: { number: number; repo: string }[];
    items: AddressItem[];
};

export type AddressRound = {
    id: number;
    at: string;
    pullRequest: { number: number; repo: string; url: string };
    tier: 'quick' | 'careful' | null;
    state: 'requested' | 'skipped' | 'done';
    sha: string | null;
    testsPassed: boolean | null;
    fixed: number;
    /** There was nothing left to change. */
    alreadyFixed: number;
    skipped: number;
    open: number;
    isQuick: boolean;
};

/** Mirrors `ReviewAddress` in `ThreadReviewAddressData`. */
export type ReviewAddress = {
    pullRequests: { url: string; number: number; repo: string; openItems: number; canAddress: boolean }[];
    isAddressing: boolean;
    plan: AddressPlan | null;
    questions: AddressQuestions | null;
    rounds: AddressRound[];
};

/** Whether a thread holds a pull request, on the pull request's review page. Mirrors `PullRequestThreadHoldData`. */
export type PullRequestThreadHold = { isHeld: boolean; threadUrl: string | null; startUrl: string | null };

/** One finding as the Review tab shows it in detail. Mirrors `ReviewFindingDetail` in `ThreadReviewFindingsData`. */
export type ReviewFindingDetail = {
    id: number;
    /** False once the finding is fixed, withdrawn or answered with "don't fix". */
    isOpen: boolean;
    severity: ReviewFindingLine['severity'];
    isQuestion: boolean;
    source: 'fast' | 'deep';
    proof: 'reproduced' | 'traced' | null;
    file: string;
    line: number;
    startLine: number | null;
    bodyHtml: string;
    /** The finding after its first sentence, which the detail already shows as its heading. Empty when there is no more. */
    restHtml: string;
    /** `capped` findings were cut by the review's limit and never posted. */
    placement: 'inline' | 'body' | 'nitpick' | 'capped';
    evidence: string | null;
    proofRun: { command: string | null; output: string | null; scriptPath: string | null } | null;
    /** The proposed replacement; `original` is empty when the finding only says what to write. */
    change: { original: string[]; replacement: string[] } | null;
    githubUrl: string | null;
    discussion: {
        thumbsUp: number | null;
        thumbsDown: number | null;
        threads: { login: string; isResolved: boolean; url: string | null; comments: { author: string; bodyHtml: string; createdAt: string | null }[] }[];
    };
};

/** Body of `threads.reviews.range`: what was pushed since Yak's review. Mirrors `ReviewRange` in `ThreadReviewRangeData`. */
export type ReviewRange = {
    from: string;
    to: string;
    commits: { sha: string; message: string; author: string; at: string | null }[];
    files: { path: string; oldPath: string | null; status: string; additions: number; deletions: number; patch: string | null }[];
    isTruncated: boolean;
};
