import { CircleAlert, GitCommitHorizontal } from 'lucide-react';
import { ViewChangesButton } from '@/components/threads/reviews/ViewChangesButton';
import { clockTime, stoppedSentence } from '@/components/threads/reviews/reviewWords';
import type { ReviewEvent } from '@/types/reviews';

/** One muted line for an event that needs no card: commits that came after the review, or a review that stopped. */
export function ReviewEventLine({ event }: { event: ReviewEvent }) {
    const number = event.pullRequest.number;

    if (event.kind === 'commits_after_review') {
        return (
            <p className="m-0 ml-9 flex items-center gap-2 text-[12.5px] text-muted" data-testid="review-commits-line" data-pull-request={number}>
                <GitCommitHorizontal size={14} aria-hidden className="shrink-0" />
                <span>New commits were pushed to #{number} after Yak's review.</span>
                <ViewChangesButton pullRequest={event.pullRequest} testId="review-commits-view" />
            </p>
        );
    }

    return (
        <p className="m-0 ml-9 flex items-start gap-2 text-[12.5px] text-muted" data-testid="review-stopped-line" data-pull-request={number} data-kind={event.failure?.kind ?? 'other'}>
            <CircleAlert size={14} aria-hidden className="mt-0.5 shrink-0 text-fail" />
            <span>
                {stoppedSentence(event.failure, number, event.kind === 'deep_stopped')}
                <span className="tnum"> · {clockTime(event.at)}</span>
            </span>
        </p>
    );
}
