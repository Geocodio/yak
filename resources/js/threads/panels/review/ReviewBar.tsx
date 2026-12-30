import { Button, cn } from '@geocodio/console-ui';
import { useMemo, useState } from 'react';
import { useIsCardInView } from '@/components/threads/conversation/review/cardsInView';
import { usePullRequestFlow } from '@/components/threads/header/merge/PullRequestFlow';
import type { ThreadReviews } from '@/types/reviews';
import type { ReviewPullRequestRef } from './reviewFocus';
import { AssignReviewer } from './AssignReviewer';
import { MergeAllBar } from './MergeAllBar';
import { ReviewWaitTip } from './ReviewWaitTip';
import { FailedChecks, FixAnywayButton, KeepFixingButton, STATUS_SURFACE, StatusButton, statusWords } from './ReviewStatusParts';
import { waitingHeadline } from './feedback/feedbackWords';
import { ErrorLine, Sentence } from './ReviewParts';
import { useItemActions } from './useReviewActions';
import { fixAnyway, focusOf, hasBar, keepFixing, notFixedItems, notFixedReason, questionOf, viewsOf } from './reviewTab';

/** More than these are in the Review tab. */
const SHOWN = 3;

/**
 * The thread's review bar, above the message box: where the review stands, what is not fixed and why, and what a person can do about it. While the
 * card of a clean review is on the screen, Merge is there: the bar then only offers a reviewer, or folds away. Questions are answered in the Review tab.
 */
export function ReviewBar({ threadId, reviews, onOpenReview, canDrive = true, mergeAllMenuId }: { threadId: string; reviews: ThreadReviews | undefined; onOpenReview: (pullRequest: ReviewPullRequestRef, select: string) => void; /** False for a viewer who can read the thread but not act in it. */ canDrive?: boolean; /** The menu that "Merge all" opens. */ mergeAllMenuId: string }) {
    const views = useMemo(() => viewsOf(reviews).filter(hasBar), [reviews]);
    const view = focusOf(views);
    const isCardInView = useIsCardInView(view?.review.pullRequest.url ?? null);
    const [refusal, setRefusal] = useState<string | null>(null);
    const items = useItemActions(threadId);
    const flow = usePullRequestFlow();
    const hasMergeAll = reviews?.mergeAll !== undefined || flow.mergeAllProgress !== null || flow.stoppedMerge !== null;

    const mergeAll = hasMergeAll && <MergeAllBar ready={reviews?.mergeAll ?? null} canDrive={canDrive} menuId={mergeAllMenuId} />;

    // Pull requests that Yak does not review have no view of their own, and can still merge together.
    if (view === null) {
        return mergeAll || null;
    }

    // What waits for the person stays in sight beside it; the rest is in the list of the menu.
    if (mergeAll !== false && view.status.tone !== 'you' && waitingHeadline(view) === null) {
        return mergeAll;
    }

    const { number, repo } = view.review.pullRequest;
    const waiting = waitingHeadline(view);
    const isMergeOnCard = waiting === null && view.status.key === 'ready' && isCardInView;
    const canAssign = waiting === null && view.status.key === 'ready' && view.status.people.canAssign && canDrive;
    const isFolded = isMergeOnCard && !canAssign;
    const { title, detail } = waiting !== null ? { title: waiting.title, detail: waiting.sub } : isMergeOnCard && canAssign ? { title: 'No reviewer assigned', detail: 'Review is optional here' } : statusWords(view.status);
    const notFixed = items.withPresses(notFixedItems(view)).filter((item) => item.request === null && item.state !== 'wont_fix');
    // Findings that Yak could not fix are decided one by one, so there is no button for all of them.
    const isDecidedPerItem = view.status.stop?.reason === 'returned' && notFixedItems(view).length > 0;
    const canDecide = canDrive && isDecidedPerItem && keepFixing(view) !== null;
    const question = view.status.key === 'needs_you' ? questionOf(view)?.question?.text : undefined;
    // The list below says the rest, so the number of rounds joins the title.
    const rounds = question === undefined && notFixed.length > 0 && view.status.counts.questions === 0 && view.status.stop?.reason === 'rounds' ? view.status.stop.rounds : null;
    const line = question ?? (rounds === null ? detail : null);
    // The button to the fix and the one beside it go below the words where the bar is narrow.
    const hasTwoButtons = canDrive && waiting === null && fixAnyway(view) !== null;
    const open = (key: string) => onOpenReview({ number, repo }, key);

    return (
        <>
        {mergeAll}
        <div className={cn('@container review-bar-fold', isFolded && 'is-folded')} inert={isFolded} data-testid="review-bar-fold">
            <section className={cn('min-h-0 overflow-hidden rounded-card border border-hair-strong transition-colors duration-300 motion-reduce:transition-none', STATUS_SURFACE[isMergeOnCard ? 'idle' : (waiting?.tone ?? view.status.tone)])} aria-label={`Feedback on #${number}`} data-testid="review-bar" data-status={view.status.key}>
                <div className={cn('flex min-h-12 items-center gap-x-3 pr-2.5 pl-3 max-sm:min-h-14', hasTwoButtons && 'flex-wrap justify-end')}>
                    <div className={cn('min-w-0 flex-1 py-2.5 text-[13.5px] leading-5 text-body', hasTwoButtons && 'basis-64')}>
                        <p className="m-0 font-semibold" role="status">
                            <span data-testid="review-bar-title">{title}</span>
                            {rounds !== null && <span className="font-normal text-muted" data-testid="review-bar-rounds"> after {rounds} {rounds === 1 ? 'round' : 'rounds'}</span>}
                            {views.length > 1 && <span className="font-normal text-muted"> · #{number}</span>}
                        </p>
                        {refusal !== null ? <p role="alert" className="m-0 text-[12.5px] leading-[18px] text-fail" data-testid="review-bar-refusal">{refusal}</p> : line === null ? <FailedChecks view={view} testId="review-bar-detail" /> : <p className="m-0 line-clamp-2 text-[12.5px] leading-[18px] text-muted" data-testid="review-bar-detail">{question === undefined ? line : <Sentence text={question} />}{waiting === null && <ReviewWaitTip status={view.status} />}</p>}
                    </div>
                    {canAssign && <AssignReviewer view={view} place="review-bar-assign" label="Assign reviewer" variant={isMergeOnCard ? 'secondary' : 'tertiary'} className="shrink-0 max-sm:h-11" />}
                    {canDrive && !isDecidedPerItem && <KeepFixingButton threadId={threadId} view={view} variant="tertiary" onRefusal={setRefusal} testId="review-bar-keep-fixing" className="-mr-1.5 shrink-0 max-sm:h-11" />}
                    {hasTwoButtons && <FixAnywayButton view={view} testId="review-bar-fix-anyway" className="-mr-1.5 mb-2.5 shrink-0 max-sm:h-11 @min-[30rem]:mb-0" />}
                    {canDrive && waiting !== null && <Button variant="primary" className="shrink-0 max-sm:h-11" onClick={() => open(waiting.itemKey)} data-testid="review-bar-action">{waiting.button}</Button>}
                    {canDrive && waiting === null && !isMergeOnCard && !(isDecidedPerItem && question === undefined) && <StatusButton threadId={threadId} view={view} isPrimary={view.status.key === 'ready'} onSelect={open} onRefusal={setRefusal} testId="review-bar-action" className={cn('shrink-0 max-sm:h-11', hasTwoButtons && 'mb-2.5 @min-[30rem]:mb-0')} />}
                </div>
                {notFixed.length > 0 && (
                    <ul className="m-0 list-none border-t border-hair px-3 py-1.5" aria-label="Not fixed" data-testid="review-bar-not-fixed">
                        {notFixed.slice(0, SHOWN).map((item) => (
                            <li key={item.key}>
                                <button type="button" onClick={() => open(item.key)} className="group block w-full cursor-pointer rounded-control py-1 text-left focus-visible:outline-2 focus-visible:outline-accent max-sm:min-h-11" data-testid={`review-bar-item-${item.key}`}>
                                    <span className="block truncate text-[13px] leading-5 text-body group-hover:underline"><Sentence text={item.sentence} /></span>
                                    <span className="line-clamp-2 text-[12.5px] leading-[18px] text-muted"><Sentence text={notFixedReason(item)} /></span>
                                </button>
                                {canDecide && (
                                    <div className="flex gap-2 pt-1 pb-2">
                                        <Button variant="secondary" className="max-sm:h-11" onClick={() => items.press({ number, repo }, item, 'retry')} aria-label={`Try again: ${item.sentence}`} data-testid={`review-bar-retry-${item.key}`}>Try again</Button>
                                        <Button variant="secondary" className="max-sm:h-11" onClick={() => items.press({ number, repo }, item, 'dismiss')} aria-label={`Don't fix: ${item.sentence}`} data-testid={`review-bar-dismiss-${item.key}`}>Don't fix</Button>
                                    </div>
                                )}
                                {items.refusals[item.key] !== undefined && <ErrorLine testId={`review-bar-refusal-${item.key}`}>{items.refusals[item.key]}</ErrorLine>}
                            </li>
                        ))}
                        {notFixed.length > SHOWN && (
                            <li>
                                <button type="button" onClick={() => open(notFixed[SHOWN].key)} className="cursor-pointer rounded-control py-1 text-[12.5px] leading-[18px] text-muted hover:text-body hover:underline focus-visible:outline-2 focus-visible:outline-accent max-sm:min-h-11" data-testid="review-bar-more">{notFixed.length - SHOWN} more</button>
                            </li>
                        )}
                        {canDecide && <li className="py-1 text-[12.5px] leading-[18px] text-muted">Or write below how you want it fixed.</li>}
                    </ul>
                )}
            </section>
        </div>
        </>
    );
}
