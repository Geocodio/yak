/** Mirrors the array shapes of `App\Http\Resources\ReviewListData`. */
export type ReviewStep = 'asked' | 'new-commits' | 'ask-reviewer' | 'ready' | 'to-self-review' | 'changes-requested' | 'waiting' | 'reviewed' | 'nobody' | 'others';

export type ReviewRow = {
    id: number;
    repo: string;
    number: number;
    title: string;
    href: string;
    issues: string[];
    isDraft: boolean;
    author: { login: string; name: string; isYou: boolean; isYak: boolean };
    approvedBy: string[];
    unsentComments: number;
    yakReview: 'ok' | 'notes' | 'none';
    additions: number;
    deletions: number;
    openedAt: string | null;
    updatedAt: string | null;
    isAsked: boolean;
    isMine: boolean;
    isNobodys: boolean;
    isOthers: boolean;
    isReviewed: boolean;
    since: string | null;
    step: ReviewStep;
};

export type ReviewListState = { state: 'not_connected' | 'loading' | 'unreachable' | 'ready'; rows: ReviewRow[] };

export type ReviewViewKey = 'for-me' | 'self' | 'nobody' | 'others' | 'reviewed' | 'all';
export type ReviewGroup = 'step' | 'repo' | 'author' | 'issue' | 'none';
export type ReviewOrder = 'oldest' | 'newest' | 'updated';
export type ReviewFilterKey = 'repo' | 'author' | 'state' | 'yak';
export type ReviewFilters = Partial<Record<ReviewFilterKey, string[]>>;

export type ReviewArrangement = { view: ReviewViewKey; filters: ReviewFilters; group: ReviewGroup; order: ReviewOrder };

export type SavedReviewView = ReviewArrangement & { id: string; name: string };
