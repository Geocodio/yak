import { useReviewCodeActions, type ReviewPullRequestRef } from '@/threads/panels/review/reviewFocus';

/** Opens Files on the commits pushed since Yak's review. Absent where the page has no Files panel. */
export function ViewChangesButton({ pullRequest, testId }: { pullRequest: ReviewPullRequestRef; testId: string }) {
    const actions = useReviewCodeActions();

    if (actions === null) {
        return null;
    }

    return (
        <button type="button" onClick={() => actions.openRange({ number: pullRequest.number, repo: pullRequest.repo })} className="shrink-0 cursor-pointer text-[12px] text-accent-text hover:underline" data-testid={testId}>
            View changes
        </button>
    );
}
