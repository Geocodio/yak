import { cn } from '@geocodio/console-ui';
import { useMemo, useState } from 'react';
import { cardEventOf } from '@/components/threads/conversation/review/reviewCard';
import type { ThreadReviews } from '@/types/reviews';
import type { ReviewPullRequestRef } from './reviewFocus';
import { STATUS_SURFACE, StatusButton, statusWords } from './ReviewStatusParts';
import { focusOf, hasBar, viewsOf } from './reviewTab';

/** The thread's review bar, above the message box: where the review stands, and at most one button. Merge is on the card of a clean review when there is one. Questions are answered in the Review tab. */
export function ReviewBar({ threadId, reviews, onOpenReview, canDrive = true, hasCards = true }: { threadId: string; reviews: ThreadReviews | undefined; onOpenReview: (pullRequest: ReviewPullRequestRef, select: string) => void; /** False for a viewer who can read the thread but not act in it. */ canDrive?: boolean; /** False for a conversation that shows no review cards. */ hasCards?: boolean }) {
    const views = useMemo(() => viewsOf(reviews).filter(hasBar), [reviews]);
    const view = focusOf(views);
    const [refusal, setRefusal] = useState<string | null>(null);

    if (view === null) {
        return null;
    }

    const { number, repo } = view.review.pullRequest;
    const { title, detail } = statusWords(view.status);
    const isMergeOnCard = hasCards && view.status.key === 'ready' && cardEventOf(reviews?.events ?? [], view.review) !== null;

    return (
        <section className={cn('flex items-center gap-3 rounded-card border border-hair-strong py-2.5 pr-2.5 pl-3', STATUS_SURFACE[view.status.tone])} aria-label={`Review of #${number}`} data-testid="review-bar" data-status={view.status.key}>
            <div className="min-w-0 flex-1 text-[13.5px] leading-5 text-body">
                <p className="m-0 font-semibold" role="status">
                    <span data-testid="review-bar-title">{title}</span>
                    {views.length > 1 && <span className="font-normal text-muted"> · #{number}</span>}
                </p>
                {refusal !== null ? <p role="alert" className="m-0 text-[12.5px] leading-[18px] text-fail" data-testid="review-bar-refusal">{refusal}</p> : detail !== null && <p className="m-0 text-[12.5px] leading-[18px] text-muted" data-testid="review-bar-detail">{detail}</p>}
            </div>
            {canDrive && !isMergeOnCard && <StatusButton threadId={threadId} view={view} isPrimary={false} onSelect={(key) => onOpenReview({ number, repo }, key)} onRefusal={setRefusal} testId="review-bar-action" className="shrink-0 max-sm:h-11" />}
        </section>
    );
}
