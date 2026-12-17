import { createContext, useContext } from 'react';

/** The pull request a review view is about. Numbers repeat across repositories, so the repository is part of it. */
export type ReviewPullRequestRef = { number: number; repo: string };

/**
 * A request, raised by a link in the conversation or the Overview, to open Files on a review's code: on one finding, or
 * on the commits pushed since Yak reviewed. A new `id` asks again.
 */
export type ReviewFocus = { id: number; pullRequest: ReviewPullRequestRef; view: 'finding' | 'range'; findingId: number | null };

/** What the review cards and the Overview can ask of the page. Absent where the Files panel is not on the page (the embedded frame). */
export type ReviewCodeActions = {
    openFinding: (pullRequest: ReviewPullRequestRef, findingId: number) => void;
    openRange: (pullRequest: ReviewPullRequestRef) => void;
};

const ReviewCodeContext = createContext<ReviewCodeActions | null>(null);

export const ReviewCodeProvider = ReviewCodeContext.Provider;

export function useReviewCodeActions(): ReviewCodeActions | null {
    return useContext(ReviewCodeContext);
}
