import { useEffect } from 'react';
import { findings as findingsRoute, range as rangeRoute } from '@/routes/threads/reviews';
import type { Fetched } from '@/types/async';
import type { ReviewFindingDetail, ReviewRange } from '@/types/reviews';
import { useJson } from '../useJson';
import type { ReviewPullRequestRef } from './reviewFocus';

/** How soon a read that is still loading is asked again. */
const LOADING_POLL_MILLISECONDS = 2500;

/** The open findings of a pull request, from the database. `null` while there is no pull request to ask about. */
export function useReviewFindings(threadId: string, pullRequest: ReviewPullRequestRef | null): { findings: ReviewFindingDetail[] | null; error: string | null } {
    const url = findingsRoute.url({ thread: threadId, number: pullRequest?.number ?? 0 }, { query: { repo: pullRequest?.repo ?? '' } });
    const { data, error } = useJson<{ findings: ReviewFindingDetail[] }>(url, pullRequest !== null);

    return { findings: pullRequest === null ? null : (data?.findings ?? null), error };
}

/** The commits and files pushed since the review. The server answers from its cache and fills it in a queued job, so this asks again while it loads. */
export function useReviewRange(threadId: string, pullRequest: ReviewPullRequestRef | null): { range: Fetched<ReviewRange> | null; error: string | null; retry: () => void } {
    const url = rangeRoute.url({ thread: threadId, number: pullRequest?.number ?? 0 }, { query: { repo: pullRequest?.repo ?? '' } });
    const { data, error, reload } = useJson<Fetched<ReviewRange>>(url, pullRequest !== null);
    const isLoading = data?.state === 'loading';

    useEffect(() => {
        if (!isLoading) {
            return;
        }
        const timer = setInterval(reload, LOADING_POLL_MILLISECONDS);

        return () => clearInterval(timer);
    }, [isLoading, reload]);

    return { range: pullRequest === null ? null : data, error, retry: reload };
}
