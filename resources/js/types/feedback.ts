import type { ActionRun } from '@/types/async';

/** What people said on one pull request. Mirrors `ThreadFeedback` in `ThreadFeedbackData`. */
export type ThreadFeedback = {
    /** `loading` until GitHub was read once; `failed` when it did not answer the last time. */
    load: 'loading' | 'failed' | 'retrying' | 'ready';
    syncedAt: string | null;
    isClosed: boolean;
    /** Whether the viewer has a GitHub account connected, so a reply can go out under their name. */
    canSendAsPerson: boolean;
    connectGitHubUrl: string;
    /** The page where a person reviews the change; `?file=&line=` opens it on a line. */
    reviewPageUrl: string;
    headline: FeedbackHeadline;
    people: FeedbackPerson[];
    items: FeedbackItem[];
    events: FeedbackEvent[];
};

export type FeedbackAuthor = { login: string; name: string; avatarUrl: string | null; isViewer: boolean };

/** The one state a person reads of a comment. Mirrors `FeedbackState`. */
export type FeedbackStateKey =
    | 'not_posted' | 'choose' | 'answer' | 'unclear' | 'decide' | 'outside'
    | 'reading' | 'next' | 'fixing' | 'writing' | 'posting'
    | 'fixed' | 'answered' | 'left' | 'note' | 'resolved'
    | 'open' | 'held';

export type FeedbackVerdict = 'approved' | 'changes_requested' | 'commented';

export type FeedbackHeadline = {
    kind: 'closed' | 'not_posted' | 'choose' | 'answer' | 'reply' | 'unclear' | 'decide' | 'outside' | 'working' | 'ask_again' | 'asked' | 'asked_again' | 'approved' | 'nobody' | 'status';
    people: FeedbackAuthor[];
    itemKey: string | null;
    /** How many comments Yak works on. */
    count: number;
    fixed: number;
    answered: number;
    at: string | null;
};

export type FeedbackPerson = {
    author: FeedbackAuthor;
    /** Somebody who may not start Yak. */
    isOutside: boolean;
    verdict: FeedbackVerdict | null;
    isAsked: boolean;
    askedAt: string | null;
    open: number;
    reviews: { key: string; verdict: FeedbackVerdict | 'dismissed' | 'comment'; at: string | null; url: string | null; itemKeys: string[] }[];
    askAgain: ActionRun | null;
    canAskAgain: boolean;
};

export type FeedbackItem = {
    key: string;
    kind: 'line' | 'review' | 'pull_request';
    state: FeedbackStateKey;
    isOpen: boolean;
    author: FeedbackAuthor;
    isOutside: boolean;
    file: string | null;
    line: number | null;
    url: string | null;
    at: string | null;
    /** The first sentence; inline code keeps its backticks. */
    sentence: string;
    html: string;
    /** Goes along with "Let Yak fix it", so Yak gets the text the person saw. */
    textHash: string;
    code: { number: number | null; text: string; change: 'added' | 'removed' | null }[];
    talk: { key: string; author: FeedbackAuthor; isYak: boolean; isOutside: boolean; html: string; at: string | null; url: string | null }[];
    /** The text that waits to be sent. */
    reply: { body: string; isFromYak: boolean; error: string | null } | null;
    /** The same for the comments that want different things. */
    clash: string | null;
    reason: string | null;
    /** Whether Yak fixed it, also while a reply under the fix waits. */
    isFixed: boolean;
    sha: string | null;
    commitUrl: string | null;
    canUndo: boolean;
};

/** One entry of the conversation: a review, a commit that fixed what somebody asked, or a request to look again. */
export type FeedbackEvent = {
    key: string;
    kind: 'reviewed' | 'fixed' | 'asked_again';
    at: string;
    author: FeedbackAuthor;
    isOutside: boolean;
    verdict: FeedbackVerdict | 'dismissed' | 'comment' | null;
    url: string | null;
    html: string;
    itemKeys: string[];
    /** How many comments stand only in the tab. */
    more: number;
    count: number;
    total: number;
    sha: string | null;
    commitUrl: string | null;
};
