import type { ReviewCommit, ReviewedPull } from '../types/review-page.ts';

/** Which commits the files show: all of the pull request, the ones after the person's review, or one commit. */
export type Range = { kind: 'all' } | { kind: 'since'; from: string; commits: number | null } | { kind: 'commit'; commit: ReviewCommit };

type PullOfRange = Pick<ReviewedPull, 'commits' | 'headSha'>;

/**
 * What changed after the commit the person reviewed. Null when they reviewed the newest commit, or never reviewed.
 * `commits` is null when that commit is not in the branch any more, after a force push.
 */
export function sinceReview({ commits, headSha }: PullOfRange, reviewedSha: string | null): Extract<Range, { kind: 'since' }> | null {
    if (reviewedSha === null || reviewedSha === headSha) {
        return null;
    }

    const position = commits.findIndex(({ sha }) => sha === reviewedSha);

    return { kind: 'since', from: reviewedSha, commits: position === -1 ? null : commits.length - position - 1 };
}

export const rangeLabel = (range: Range): string => (range.kind === 'all' ? 'All changes' : range.kind === 'since' ? 'Since your review' : range.commit.title);

/** The two commits to compare; null for all changes of the pull request. */
export function commitsOf(range: Range, headSha: string): { from: string; head: string } | null {
    if (range.kind === 'since') {
        return { from: range.from, head: headSha };
    }

    return range.kind === 'commit' && range.commit.parentSha !== null ? { from: range.commit.parentSha, head: range.commit.sha } : null;
}

/** The file to read next: the first one that is not viewed after the open one, else the first one above it. */
export function nextUnviewed(paths: string[], isViewed: (path: string) => boolean, current: string | null): string | null {
    const start = current === null ? 0 : paths.indexOf(current) + 1;

    return [...paths.slice(start), ...paths.slice(0, start)].find((path) => path !== current && !isViewed(path)) ?? null;
}
