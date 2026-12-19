import { createContext, useContext } from 'react';
import type { ThreadReviews } from '@/types/reviews';

/** The pull request a review view is about. Numbers repeat across repositories, so the repository is part of it. */
export type ReviewPullRequestRef = { number: number; repo: string };

/** A request, raised by a review link, to open Files on the commits pushed since Yak reviewed. A new `id` asks again. */
export type ReviewFocus = { id: number; pullRequest: ReviewPullRequestRef; view: 'range' };

/**
 * A request to open the Review tab on a pull request, and on one thing in it: an item (`finding:12`, `thread:3`), a
 * round (`round:r2`) or the commits between two rounds (`compare:r1:r2`). A new `id` asks again.
 */
export type ReviewTarget = { id: number; pullRequest: ReviewPullRequestRef | null; select: string | null };

/** What the review rows and the Overview can ask of the page. Absent where the dock is not on the page (the embedded frame). */
export type ReviewCodeActions = {
    openReview: (pullRequest: ReviewPullRequestRef | null, select?: string | null) => void;
    openFinding: (pullRequest: ReviewPullRequestRef, findingId: number) => void;
    openRange: (pullRequest: ReviewPullRequestRef) => void;
    /** The header menu that merges; null where the page shows none, and Merge leads to GitHub. */
    mergeMenuId: string | null;
};

const ReviewCodeContext = createContext<ReviewCodeActions | null>(null);

export const ReviewCodeProvider = ReviewCodeContext.Provider;

export function useReviewCodeActions(): ReviewCodeActions | null {
    return useContext(ReviewCodeContext);
}

const ThreadReviewsContext = createContext<ThreadReviews | undefined>(undefined);

/** The thread's reviews, for the parts of the page that get no panel props, such as the Review tab's badge. */
export const ThreadReviewsProvider = ThreadReviewsContext.Provider;

export function useThreadReviews(): ThreadReviews | undefined {
    return useContext(ThreadReviewsContext);
}
