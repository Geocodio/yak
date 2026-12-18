import { useEffect, useState } from 'react';
import { findings as findingsRoute, range as rangeRoute } from '@/routes/threads/reviews';
import type { Fetched } from '@/types/async';
import type { ReviewFindingDetail, ReviewRange } from '@/types/reviews';
import { useJson } from '../useJson';
import type { ReviewPullRequestRef } from './reviewFocus';

/** How soon a read that is still loading is asked again. */
const LOADING_POLL_MILLISECONDS = 2500;

/**
 * The findings of a pull request, from the database. `null` while there is no pull request to ask about or nothing
 * came yet. `updatedAt` is when this page last got them, for the refreshing hint.
 */
export function useReviewFindings(threadId: string, pullRequest: ReviewPullRequestRef | null): { findings: ReviewFindingDetail[] | null; error: string | null; isLoading: boolean; isRefreshing: boolean; updatedAt: string | null; reload: () => void } {
    const url = findingsRoute.url({ thread: threadId, number: pullRequest?.number ?? 0 }, { query: { repo: pullRequest?.repo ?? '' } });
    const { data, error, isLoading, isRefreshing, reload } = useJson<{ findings: ReviewFindingDetail[] }>(url, pullRequest !== null);
    const [updatedAt, setUpdatedAt] = useState<string | null>(null);

    useEffect(() => setUpdatedAt(data === null ? null : new Date().toISOString()), [data]);

    return { findings: pullRequest === null ? null : (data?.findings ?? null), error, isLoading, isRefreshing, updatedAt, reload };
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
