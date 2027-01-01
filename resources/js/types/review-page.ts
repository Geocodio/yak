import type { ActionRun, Fetched } from './async';
import type { RelatedTicket, LinearLabel } from './linear';
import type { ReviewFindingDetail } from './reviews';

/** Mirrors the array shapes of `App\Http\Resources\ReviewPageData`, `ReviewVideoData`, `ReviewReads`, `ReviewIssues` and `ReviewQueue`. */

export type ReviewPerson = { login: string; name: string; avatarUrl: string | null; isBot: boolean };

export type ReviewCheck = { name: string; state: 'passing' | 'failing' | 'running' | 'skipped'; url: string | null };

export type ReviewCommit = { sha: string; title: string; at: string; author: string; parentSha: string | null };

export type ReviewThread = {
    id: string;
    path: string;
    side: 'new' | 'old';
    line: number | null;
    startLine: number | null;
    originalLine: number | null;
    isResolved: boolean;
    isOutdated: boolean;
    comments: { id: string; author: ReviewPerson; createdAt: string; url: string; isMine: boolean; bodyHtml: string }[];
};

export type ReviewedPull = {
    number: number;
    title: string;
    titleHtml: string;
    url: string;
    state: 'open' | 'merged' | 'closed';
    isDraft: boolean;
    author: ReviewPerson;
    isAuthor: boolean;
    createdAt: string;
    bodyHtml: string;
    baseBranch: string;
    headBranch: string;
    headSha: string;
    additions: number;
    deletions: number;
    fileCount: number;
    checks: ReviewCheck[];
    reviewers: { person: ReviewPerson; state: 'waiting' | 'approved' | 'changes_requested' | 'commented' | 'dismissed' }[];
    needsApproval: boolean;
    commits: ReviewCommit[];
    lastReview: { sha: string | null; state: 'approved' | 'changes_requested' | 'commented' | 'dismissed'; at: string; url: string } | null;
    threads: ReviewThread[];
};

/** `headSha` is the commit whose diff the line belongs to. */
export type DraftComment = { id: string; place: string; startLine: number | null; headSha: string | null; body: string; quote: string | null; state: 'saved' | 'saving' | 'failed' | 'delete_failed' | 'kept'; error: string | null };

/** `viewed` holds only the files with a mark: `changed` is a file with new changes since the person viewed it. */
export type ReviewDraft = { comments: DraftComment[]; viewed: Record<string, 'viewed' | 'changed'>; viewedError: string | null; selfReview: { sha: string; at: string } | null };

export type ReviewIssueText = {
    identifier: string;
    ticket: RelatedTicket & { priority: number; estimate: number | null; labels: LinearLabel[] };
    bodyHtml: string;
    assigneeName: string | null;
    parent: (RelatedTicket & { childCount: number; doneCount: number }) | null;
    children: RelatedTicket[];
    relations: { kind: 'blockedBy' | 'blocking' | 'related'; ticket: RelatedTicket }[];
    comments: { author: string; html: string; createdAt: string }[];
};

/** `origin` is what links it: a thread, the text of the pull request, or only Linear. */
export type ReviewIssue = { identifier: string; origin: 'thread' | 'text' | 'linear'; state: Fetched<unknown>['state']; data: ReviewIssueText | null };

export type YakFinding = Pick<ReviewFindingDetail, 'id' | 'severity' | 'isQuestion' | 'file' | 'line' | 'startLine' | 'change'> & { isOpen: boolean; /** The commit whose lines it counts. */ sha: string | null; restHtml: string; title: string; titleHtml: string };

export type YakReviewData = { summaryHtml: string; sha: string | null; submittedAt: string | null; url: string; findings: YakFinding[] };

export type ReviewVideo = { url: string | null; posterUrl: string | null; durationSeconds: number; chapters: { title: string; startSeconds: number }[]; screenshots: { url: string; caption: string | null }[] };

export type PossibleReviewer = { login: string; name: string; avatarUrl: string | null; recentCommits: number; waitingReviews: number };

export type ReviewPageProps = {
    repository: { slug: string; name: string; fullName: string; isPublic: boolean };
    number: number;
    url: string;
    pull: Fetched<{ access: 'ready' | 'needs_token' | 'missing'; pull: ReviewedPull | null }>;
    draft: ReviewDraft;
    issues: { canLink: boolean; state: Fetched<unknown>['state']; items: ReviewIssue[] };
    yakReview: YakReviewData | null;
    video: ReviewVideo | null;
    /** Whether this Yak runs a pull request for its reviewer. Without it the page has no App and records no video. */
    hasRunningCopy: boolean;
    reviewers: PossibleReviewer[];
    next: { title: string; repo: string; number: number; url: string } | null;
    threadUrl: string | null;
    actionRuns: Partial<Record<'submit' | 'ask' | 'merge' | 'link-issue' | 'unlink-issue', ActionRun>>;
};

/** A file of the change as GitHub lists it. Without a patch it is binary, or too large for GitHub. */
export type ReviewFile = { path: string; oldPath: string | null; status: string; additions: number; deletions: number; patch: string | null };

/** `isTruncated` says that GitHub can have left files out. */
export type ReviewFiles = { files: ReviewFile[]; isRewritten: boolean; isTruncated: boolean };
