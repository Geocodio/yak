/** A thread that works on a pull request or branch already; mirrors `App\Services\Threads\ExistingWork\ExistingWorkThreads`. */
export type ExistingWorkThread = {
    id: string;
    /** False for a teammate's private thread: its title and its activity stay hidden. */
    isVisible: boolean;
    title: string | null;
    lastActiveAt: string | null;
    owner: { name: string; firstName: string } | null;
    request: 'none' | 'pending' | 'declined';
};

/** Mirrors `App\Services\Threads\ExistingWork\OpenWorkList`. */
export type OpenPullRequest = {
    repo: string;
    number: number;
    title: string;
    url: string;
    branch: string;
    isDraft: boolean;
    isMine: boolean;
    isFork: boolean;
    author: string | null;
    failedChecks: number;
    thread: ExistingWorkThread | null;
    /** Yak's stored review of the pull request; only while thread reviews are on. */
    review?: { isReviewed: boolean; openFindings: number; mustFix: number };
};

export type OpenBranch = { name: string; thread: ExistingWorkThread | null };

export type OpenWorkList = { defaultBranch: string; pullRequests: OpenPullRequest[]; branches: OpenBranch[]; hasMore: boolean };

/** The work a new thread continues, as picked on the start form. */
export type PickedWork = { repo: string; branch: string; pullRequest: { number: number; title: string } | null; thread: ExistingWorkThread | null };
