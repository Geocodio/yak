import { ChevronRight, GitCommitHorizontal, Wrench } from 'lucide-react';
import type { ReactNode } from 'react';
import { YakMarkFace } from '@/components/brand/YakMark';
import { ViewChangesButton } from '@/components/threads/reviews/ViewChangesButton';
import { roundLine } from '@/components/threads/reviews/reviewAddress';
import { clockTime, reviewResult, stoppedSentence } from '@/components/threads/reviews/reviewWords';
import { useReviewCodeActions, type ReviewPullRequestRef } from '@/threads/panels/review/reviewFocus';
import type { AddressPlan, AddressRound, ReviewEvent } from '@/types/reviews';

/** One quiet line of review history, with "Open" taking the person to the Feedback tab on what it is about. */
export function HistoryRow({ icon, title, sub, testId, pullRequest, select, extra }: { icon: ReactNode; title: ReactNode; sub?: ReactNode; testId: string; pullRequest: ReviewPullRequestRef | null; select?: string | null; extra?: ReactNode; iconClass?: string }) {
    const actions = useReviewCodeActions();

    return (
        <div className="ml-9 flex min-w-0 items-start gap-2 py-1 text-[12.5px] leading-5 text-muted" data-testid={testId}>
            <span className="grid size-5 flex-none place-items-center">
                {icon}
            </span>
            <span className="min-w-0 flex-1">
                <span className="font-medium text-body">{title}</span>
                {sub !== undefined && sub !== null && sub !== '' && <span> · {sub}</span>}
            </span>
            {extra}
            {actions !== null && (
                <button type="button" onClick={() => actions.openReview(pullRequest, select ?? null)} title="Open in Feedback" className="inline-flex h-5 flex-none cursor-pointer items-center gap-1 rounded-[6px] px-1.5 whitespace-nowrap text-muted hover:bg-panel-2 hover:text-body focus-visible:outline-2 focus-visible:outline-accent" data-testid={`${testId}-open`}>
                    Open
                    <ChevronRight size={12} aria-hidden />
                </button>
            )}
        </div>
    );
}

/**
 * A review event as one line of the conversation's history: a review posted, a deep review that finished, new commits
 * after a review, or a review that stopped. The detail lives in the Feedback tab. A follow-up says which round
 * of fixes it checked. `isOnlyPullRequest` leaves out the number that a thread with one pull request does not need.
 */
export function ReviewEventLine({ event, isOnlyPullRequest = true }: { event: ReviewEvent; isOnlyPullRequest?: boolean }) {
    const number = event.pullRequest.number;
    const pullRequest = { number, repo: event.pullRequest.repo };
    const where = isOnlyPullRequest ? null : `#${number}`;

    switch (event.kind) {
        case 'review_posted':
            return <HistoryRow icon={<YakMarkFace className="size-4" />} title={event.isFollowUp ? `Round ${event.round - 1} checked` : `Yak checked #${number}`} sub={event.isFollowUp ? [where, reviewResult(event)].filter(Boolean).join(' · ') : event.verdict} testId="review-history-review" pullRequest={pullRequest} select={`round:r${event.round}`} />;
        case 'deep_finished':
            return <HistoryRow icon={<YakMarkFace className="size-4" />} title="Deep check" sub={[where, reviewResult(event)].filter(Boolean).join(' · ')} testId="review-history-deep" pullRequest={pullRequest} select={`round:deep${event.round}`} />;
        case 'commits_after_review':
            return <HistoryRow icon={<GitCommitHorizontal size={13} aria-hidden className="text-faint" />} title={`New commits on #${number}`} sub="after Yak's check" testId="review-commits-line" pullRequest={pullRequest} extra={<ViewChangesButton pullRequest={event.pullRequest} testId="review-commits-view" />} />;
        default:
            return <HistoryRow icon={<YakMarkFace className="size-4" />} title={stoppedSentence(event.failure, number, event.kind === 'deep_stopped')} sub={clockTime(event.at)} testId="review-stopped-line" pullRequest={pullRequest} />;
    }
}

/** An address turn as one line: what Yak is doing about the review, or what it did. */
export function AddressPlanLine({ plan }: { plan: AddressPlan }) {
    const fixed = plan.items.filter((item) => item.status === 'fixed').length;
    const asking = plan.items.filter((item) => item.status === 'asking').length;
    const numbers = plan.pullRequests.map((pullRequest) => `#${pullRequest.number}`).join(', ');
    const sub = [fixed > 0 ? `${fixed} fixed` : null, asking > 0 ? `${asking} ${asking === 1 ? 'decision' : 'decisions'} for you` : null].filter(Boolean).join(' · ');
    const first = plan.pullRequests[0];

    return <HistoryRow icon={<Wrench size={13} aria-hidden className="text-faint" />} title={plan.isRunning ? `Yak is addressing the feedback on ${numbers}` : `Yak addressed the feedback on ${numbers}`} sub={sub} testId="review-history-address" pullRequest={plan.pullRequests.length === 1 && first !== undefined ? first : null} />;
}

/** What an address round did, as one line. */
export function AddressRoundLine({ round }: { round: AddressRound }) {
    return <HistoryRow icon={<Wrench size={13} aria-hidden className="text-faint" />} title={roundLine(round)} testId={`address-round-${round.id}`} pullRequest={{ number: round.pullRequest.number, repo: round.pullRequest.repo }} />;
}
