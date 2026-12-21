import { cn } from '@geocodio/console-ui';
import { useMemo, useState } from 'react';
import { useIsCardInView } from '@/components/threads/conversation/review/cardsInView';
import type { ThreadReviews } from '@/types/reviews';
import type { ReviewPullRequestRef } from './reviewFocus';
import { AssignReviewer } from './AssignReviewer';
import { ReviewWaitTip } from './ReviewWaitTip';
import { KeepFixingButton, STATUS_SURFACE, StatusButton, statusWords } from './ReviewStatusParts';
import { focusOf, hasBar, viewsOf } from './reviewTab';

/**
 * The thread's review bar, above the message box: where the review stands, and what a person can do about it. While the
 * card of a clean review is on the screen, Merge is there: the bar then only offers a reviewer, or folds away. Questions are answered in the Review tab.
 */
export function ReviewBar({ threadId, reviews, onOpenReview, canDrive = true }: { threadId: string; reviews: ThreadReviews | undefined; onOpenReview: (pullRequest: ReviewPullRequestRef, select: string) => void; /** False for a viewer who can read the thread but not act in it. */ canDrive?: boolean }) {
    const views = useMemo(() => viewsOf(reviews).filter(hasBar), [reviews]);
    const view = focusOf(views);
    const isCardInView = useIsCardInView(view?.review.pullRequest.url ?? null);
    const [refusal, setRefusal] = useState<string | null>(null);

    if (view === null) {
        return null;
    }

    const { number, repo } = view.review.pullRequest;
    const isMergeOnCard = view.status.key === 'ready' && isCardInView;
    const canAssign = view.status.key === 'ready' && view.status.people.canAssign && canDrive;
    const isFolded = isMergeOnCard && !canAssign;
    const { title, detail } = isMergeOnCard && canAssign ? { title: 'No reviewer assigned', detail: 'Review is optional here' } : statusWords(view.status);

    return (
        <div className={cn('review-bar-fold', isFolded && 'is-folded')} inert={isFolded} data-testid="review-bar-fold">
            <section className={cn('flex min-h-0 items-center gap-3 overflow-hidden rounded-card border border-hair-strong pr-2.5 pl-3 transition-colors duration-300 motion-reduce:transition-none', STATUS_SURFACE[isMergeOnCard ? 'idle' : view.status.tone])} aria-label={`Review of #${number}`} data-testid="review-bar" data-status={view.status.key}>
                <div className="min-w-0 flex-1 py-2.5 text-[13.5px] leading-5 text-body">
                    <p className="m-0 font-semibold" role="status">
                        <span data-testid="review-bar-title">{title}</span>
                        {views.length > 1 && <span className="font-normal text-muted"> · #{number}</span>}
                    </p>
                    {refusal !== null ? <p role="alert" className="m-0 text-[12.5px] leading-[18px] text-fail" data-testid="review-bar-refusal">{refusal}</p> : detail !== null && <p className="m-0 text-[12.5px] leading-[18px] text-muted" data-testid="review-bar-detail">{detail}<ReviewWaitTip status={view.status} /></p>}
                </div>
                {canAssign && <AssignReviewer view={view} place="review-bar-assign" label="Assign reviewer" variant={isMergeOnCard ? 'secondary' : 'tertiary'} className="shrink-0 max-sm:h-11" />}
                {canDrive && <KeepFixingButton threadId={threadId} view={view} variant="tertiary" onRefusal={setRefusal} testId="review-bar-keep-fixing" className="-mr-1.5 shrink-0 max-sm:h-11" />}
                {canDrive && !isMergeOnCard && <StatusButton threadId={threadId} view={view} isPrimary={false} onSelect={(key) => onOpenReview({ number, repo }, key)} onRefusal={setRefusal} testId="review-bar-action" className="shrink-0 max-sm:h-11" />}
            </section>
        </div>
    );
}
