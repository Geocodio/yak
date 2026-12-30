import type { BoardRow, PullRequestLink } from '@/types/redesign';

type Page<Row, Link> = { isSubThread: boolean; familyPullRequests: Link[]; pullRequest: { number: number; url: string; state: 'open' | 'merged' | 'closed' } | null; rows: Row[] };

/** The menu of the phone's row and of the two buttons of the desktop header, for whoever else opens one. */
export const PHONE_PULL_REQUEST_MENU = 'phone-pull-request';
export const FAMILY_MENU = 'thread-header-pull-requests';
export const OWN_MENU = 'view-pull-request';
/** The same menu over the review bar: for "Merge all", and where the header has none. */
export const BAR_MENU = 'review-bar-pull-requests';

type Header = { /** The review bar is on the page. */ hasBar: boolean; /** The header of an idea shows no pull request. */ isIdea?: boolean; isDesktop: boolean; canDrive: boolean; isThreadOpen: boolean; pullRequest: Pick<PullRequestLink, 'state'> | null };

/** Whether the desktop header has the arrow beside the thread's own pull request; without it the button only leads there. */
export function hasOwnMenu({ canDrive, isThreadOpen, pullRequest }: Omit<Header, 'isDesktop' | 'isIdea' | 'hasBar'>): boolean {
    return canDrive && pullRequest !== null && (pullRequest.state === 'merged' || (isThreadOpen && pullRequest.state === 'open'));
}

/** The menu that merges what the page shows, for Merge elsewhere on the page: the header's, else the one over the review bar. */
export function mergeMenuOf({ isFamily, only }: { isFamily: boolean; only: object | null }, header: Header): string | null {
    if (!header.canDrive || (!isFamily && only === null)) {
        return null;
    }

    if (header.isIdea !== true) {
        if (!header.isDesktop) {
            return PHONE_PULL_REQUEST_MENU;
        }
        if (isFamily || hasOwnMenu(header)) {
            return isFamily ? FAMILY_MENU : OWN_MENU;
        }
    }

    return header.hasBar ? BAR_MENU : null;
}

/**
 * What the header of a thread says about pull requests: a list when more than one piece of work is or will be a pull
 * request, else the only one there is. That can be the one of a sub-thread, which the thread itself does not have.
 */
export function pullRequestFamily<Row extends Pick<BoardRow, 'pullRequest' | 'state' | 'threadId'>, Link extends Pick<PullRequestLink, 'number' | 'url' | 'state'>>({ isSubThread, familyPullRequests, pullRequest, rows }: Page<Row, Link>) {
    // The sub-threads still at work without a pull request of their own; some of them work on one that is listed already.
    const withoutPullRequest = rows.filter((row) => row.pullRequest === null && !['done', 'closed', 'stopped'].includes(row.state));
    // A sub-thread shows its own pull request; the whole family stands on the main thread.
    const isFamily = !isSubThread && familyPullRequests.length > 0 && familyPullRequests.length + withoutPullRequest.length > 1;
    const [first] = familyPullRequests;
    const only = pullRequest ?? (isSubThread || first === undefined ? null : { number: first.number, url: first.url, state: first.state === 'draft' ? ('open' as const) : first.state });

    /** The sub-thread that a pull request belongs to. */
    const threadIdOf = (url: string): string | null => rows.find((row) => row.pullRequest?.url === url)?.threadId ?? null;

    return { withoutPullRequest, isFamily, only: isFamily ? null : only, threadIdOf };
}
