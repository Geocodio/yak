import { Skeleton, cn } from '@geocodio/console-ui';
import { MessageSquare } from 'lucide-react';
import { useMemo } from 'react';
import { YakAvatar } from '@/components/brand/YakAvatar';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { initialsOfLogin, teammateText } from '@/components/threads/reviews/reviewWords';
import { useContentEntrance } from '@/lib/useContentEntrance';
import type { PanelProps } from '@/threads/panels';
import { STATUS_DOT, statusWords } from '@/threads/panels/review/ReviewStatusParts';
import { useReviewCodeActions } from '@/threads/panels/review/reviewFocus';
import { viewsOf, type ReviewView } from '@/threads/panels/review/reviewTab';
import { OverviewGroup } from './OverviewRow';

/** Who said what: Yak's verdict, then each teammate's latest word. */
function Voices({ view }: { view: ReviewView }) {
    const { review } = view;

    return (
        <span className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[12px] text-muted">
            {review.round > 0 && (
                <span className="inline-flex items-center gap-1">
                    <YakAvatar className="size-3.5 rounded-[4px]" />
                    {review.verdict ?? 'Checked'}
                </span>
            )}
            {review.teammates.map((teammate) => (
                <span key={teammate.login} className="inline-flex items-center gap-1" data-testid={`review-teammate-${teammate.login}`}>
                    <PersonAvatar name={teammate.name} initials={initialsOfLogin(teammate.login)} size={16} />
                    <span className={cn(teammate.state === 'approved' && 'text-ok')}>{teammateText(teammate)}</span>
                </span>
            ))}
        </span>
    );
}

/** The Feedback group of the Overview rail: one status line per pull request, which opens the Feedback tab. */
export function ReviewsGroup({ thread, reviews }: Pick<PanelProps, 'thread' | 'reviews'>) {
    const views = useMemo(() => viewsOf(reviews), [reviews]);
    const actions = useReviewCodeActions();
    const rows = reviews?.pullRequests ?? [];
    const entrance = useContentEntrance(reviews === undefined);
    const isOpeningPullRequest = thread.pullRequestOpening?.state === 'opening' || thread.pullRequestOpening?.state === 'held';

    if (reviews !== undefined && rows.length === 0 && !isOpeningPullRequest) {
        return null;
    }

    return (
        <OverviewGroup
            title="Feedback"
            testId="overview-reviews"
            icon={<MessageSquare size={14} aria-hidden className="text-muted" />}
            aside={
                actions !== null && views.length > 0 ? (
                    <button type="button" onClick={() => actions.openReview(null)} className="ml-auto cursor-pointer text-[12px] font-normal text-accent-text hover:underline" data-testid="overview-reviews-open">
                        Open feedback
                    </button>
                ) : undefined
            }
        >
            {reviews === undefined ? (
                <div className="flex flex-col gap-2" data-testid="reviews-loading" aria-busy="true">
                    <Skeleton className="h-4 w-1/2" />
                    <Skeleton className="h-4 w-5/6" />
                </div>
            ) : views.length === 0 ? (
                <p className={cn('m-0 text-[12.5px] text-muted', entrance)} data-testid="reviews-empty">
                    Yak checks the change once there is a pull request.
                </p>
            ) : (
                <ul className={cn('m-0 flex list-none flex-col gap-1 p-0', entrance)}>
                    {views.map((view) => {
                        const { title, detail } = statusWords(view.status);
                        const { pullRequest } = view.review;
                        const content = (
                            <>
                                <span aria-hidden className={cn('mt-1.5 size-2 flex-none rounded-pill', STATUS_DOT[view.status.tone])} />
                                <span className="min-w-0 flex-1">
                                    <span className="block text-[13px] text-body">
                                        <span className="font-mono text-[11.5px]">#{pullRequest.number}</span> · {title}{detail !== null && <span className="text-muted"> · {detail}</span>}
                                    </span>
                                    {views.length === 1 && <Voices view={view} />}
                                </span>
                            </>
                        );

                        return (
                            <li key={pullRequest.url}>
                                {actions === null ? (
                                    <div className="flex items-start gap-2 py-1" data-testid={`review-line-${pullRequest.number}`} data-tone={view.status.tone}>
                                        {content}
                                    </div>
                                ) : (
                                    <button type="button" onClick={() => actions.openReview({ number: pullRequest.number, repo: pullRequest.repo })} className="-mx-2 flex w-[calc(100%+1rem)] cursor-pointer items-start gap-2 rounded-control px-2 py-1 text-left hover:bg-panel-2 focus-visible:outline-2 focus-visible:outline-accent" data-testid={`review-line-${pullRequest.number}`} data-tone={view.status.tone}>
                                        {content}
                                    </button>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </OverviewGroup>
    );
}
