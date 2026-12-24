import type { BoardRow, PullRequestLink } from '@/types/redesign';

type Page<Row, Link> = { isSubThread: boolean; familyPullRequests: Link[]; pullRequest: { number: number; url: string; state: 'open' | 'merged' | 'closed' } | null; rows: Row[] };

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
