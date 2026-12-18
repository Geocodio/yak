import { router } from '@inertiajs/react';
import { Badge, Button, Skeleton, Tooltip, cn } from '@geocodio/console-ui';
import { Clock, Gauge, Loader2, ScanSearch } from 'lucide-react';
import { useState } from 'react';
import { YakAvatar } from '@/components/brand/YakAvatar';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { RUN_KIND, useThreadRun } from '@/components/threads/actions/threadActionRuns';
import { useNow } from '@/components/threads/board/useNow';
import { COLLAPSE_FROM, TIER_LABEL, clockTime, elapsedText, failureLine, hasLimitLifted, initialsOfLogin, skipText, stateTone, stateWord, teammateText, type StateTone } from '@/components/threads/reviews/reviewWords';
import { ViewChangesButton } from '@/components/threads/reviews/ViewChangesButton';
import { requestReview } from '@/routes/threads';
import { address as addressReview } from '@/routes/threads/reviews';
import type { PanelProps } from '@/threads/panels';
import type { PullRequestReview, ReviewAddress, ReviewTeammate } from '@/types/reviews';
import { OverviewGroup } from './OverviewRow';

const TONE_TEXT: Record<StateTone, string> = { ok: 'text-ok', fail: 'text-fail', warn: 'text-warn', running: 'text-info', muted: 'text-muted' };
const TONE_PILL: Record<StateTone, string> = { ok: 'bg-ok-soft text-ok', fail: 'bg-fail-soft text-fail', warn: 'bg-warn-soft text-warn', running: 'bg-info-soft text-info', muted: 'bg-panel-2 text-muted' };

function shortRepo(repo: string): string {
    return repo.includes('/') ? repo.slice(repo.indexOf('/') + 1) : repo;
}

function Spin({ size = 13 }: { size?: number }) {
    return <Loader2 size={size} aria-hidden className="shrink-0 animate-spin text-info motion-reduce:animate-none" />;
}

/** The open findings by weight, as small numbers: must-fix, should-fix and nits. */
function Counts({ review }: { review: PullRequestReview }) {
    const items = [
        { key: 'must', value: review.counts.mustFix, className: 'bg-fail-soft text-fail', label: 'must fix' },
        { key: 'should', value: review.counts.shouldFix, className: 'bg-warn-soft text-warn', label: 'should fix' },
        { key: 'nits', value: review.counts.nits, className: 'bg-panel-2 text-muted', label: review.counts.nits === 1 ? 'nit' : 'nits' },
    ].filter((item) => item.value > 0);

    if (review.round === 0 || items.length === 0) {
        return null;
    }

    return (
        <span className="ml-auto flex shrink-0 items-center gap-1" data-testid={`review-counts-${review.pullRequest.number}`}>
            {items.map((item) => (
                <span key={item.key} className={cn('tnum inline-flex min-w-[18px] items-center justify-center rounded-chip px-1 text-[11px] font-medium', item.className)} aria-label={`${item.value} ${item.label}`}>
                    {item.value}
                </span>
            ))}
        </span>
    );
}

function TierBadge({ review }: { review: PullRequestReview }) {
    if (review.tier === null) {
        return null;
    }

    const reasons = review.tier.reasons.map((reason) => reason.text).join(' ');
    const label = review.tier.level === 'careful' ? reasons : 'Low risk, no must-fix finding and no deep review called for.';

    return (
        <Tooltip label={label}>
            <span tabIndex={0} className="inline-flex shrink-0" data-testid={`review-tier-${review.pullRequest.number}`}>
                <Badge tone={review.tier.level === 'careful' ? 'accent' : 'neutral'}>{TIER_LABEL[review.tier.level]}</Badge>
            </span>
        </Tooltip>
    );
}

/** Asks Yak to review the pull request again, through the thread's own review request. */
function RequestReviewButton({ review, threadId, label, disabledLabel }: { review: PullRequestReview; threadId: string; label: string; disabledLabel?: string }) {
    const run = useThreadRun(RUN_KIND.requestReview);
    const isPending = run?.status === 'pending';

    return (
        <Button
            variant="secondary"
            className="h-7 px-2.5 text-[12px]"
            pending={isPending}
            pendingLabel="Requesting a review"
            disabled={disabledLabel !== undefined}
            onClick={() => router.post(requestReview.url(threadId), {}, { preserveScroll: true })}
            data-testid={`review-retry-${review.pullRequest.number}`}
        >
            {disabledLabel ?? label}
        </Button>
    );
}

function YakLine({ review, threadId, now }: { review: PullRequestReview; threadId: string; now: number }) {
    const { counts, failure, deep } = review;
    const number = review.pullRequest.number;
    const line = (children: React.ReactNode, extra?: React.ReactNode) => (
        <div className="flex min-h-6 items-center gap-2" data-testid={`review-yak-line-${number}`} data-state={review.state}>
            <YakAvatar className="size-[18px] rounded-[6px]" />
            <span className="shrink-0 text-body">Yak</span>
            {children}
            {extra}
        </div>
    );

    switch (review.state) {
        case 'off':
            return line(
                <span className="text-muted">Reviews off</span>,
                review.settingsUrl !== null && (
                    <a href={review.settingsUrl} className="ml-auto text-[12px] text-accent-text hover:underline" data-testid={`review-settings-${number}`}>
                        Review settings
                    </a>
                ),
            );
        case 'skipped':
            return line(<span className="min-w-0 text-muted">{skipText(review.skip?.code ?? '', review.skip?.reason ?? 'not reviewed')}</span>);
        case 'none':
            return line(<span className="text-muted">Not reviewed</span>);
        case 'queued':
            return line(<span className="text-muted">Review queued</span>);
        case 'reviewing':
            return line(
                <>
                    <Spin />
                    <span className="text-info">Reviewing</span>
                    {review.startedAt !== null && <span className="tnum text-[12px] text-muted">{elapsedText(review.startedAt, now)}</span>}
                </>,
            );
        case 'deep_running':
        case 'deep_held':
        case 'deep_failed':
        case 'reviewed':
        case 'stale':
            return (
                <>
                    {line(
                        <>
                            {review.state === 'reviewed' && <span className={cn('truncate', TONE_TEXT[stateTone(review)])}>{review.verdict ?? 'Reviewed'}</span>}
                            {review.state === 'stale' && <span className="truncate text-muted">reviewed <code className="font-mono text-[12px]">{review.reviewedSha?.slice(0, 7)}</code></span>}
                            {review.state === 'deep_running' && <span className="truncate text-muted">{review.verdict ?? 'Fast review'}</span>}
                            {review.state === 'deep_held' && <span className="truncate text-muted">{review.verdict ?? 'Fast review'}</span>}
                            {review.state === 'deep_failed' && <span className="truncate text-warn">Deep review didn't finish</span>}
                        </>,
                        <Counts review={review} />,
                    )}
                    {review.state === 'reviewed' && counts.mustFix + counts.shouldFix + counts.nits === 0 && review.round > 0 && <p className="m-0 pl-[26px] text-[12px] text-muted">No open findings</p>}
                    {review.state === 'stale' && (
                        <div className="flex items-center gap-2 pl-[26px] text-[12px] text-warn" data-testid={`review-stale-${number}`}>
                            <span className="min-w-0 flex-1">New commits since this review</span>
                            <ViewChangesButton pullRequest={review.pullRequest} testId={`review-view-changes-${number}`} />
                            {review.canRequestReview && <RequestReviewButton review={review} threadId={threadId} label="Re-review" />}
                        </div>
                    )}
                    {review.state === 'deep_running' && (
                        <div className="pl-[26px]" data-testid={`review-deep-${number}`}>
                            <div className="flex items-center gap-1.5 text-[12px] text-muted">
                                <Spin size={12} />
                                <span>Deep review</span>
                                {deep?.done !== null && deep?.total !== null && deep !== null && <span className="tnum ml-auto">{deep.done}/{deep.total}</span>}
                            </div>
                            {deep?.done !== null && deep?.total !== null && deep !== null && deep.total > 0 && (
                                <div className="mt-1 h-[3px] overflow-hidden rounded-pill bg-panel-2" role="progressbar" aria-label="Deep review progress" aria-valuemin={0} aria-valuemax={deep.total} aria-valuenow={deep.done}>
                                    <div className="h-full rounded-pill bg-info" style={{ width: `${Math.round((deep.done / deep.total) * 100)}%` }} />
                                </div>
                            )}
                        </div>
                    )}
                    {review.state === 'deep_held' && deep !== null && (
                        <p className="m-0 flex items-center gap-1.5 pl-[26px] text-[12px] text-warn" data-testid={`review-held-${number}`}>
                            <Clock size={12} aria-hidden className="shrink-0" />
                            {deep.heldUntil !== null ? `Deep review at ${clockTime(deep.heldUntil)}` : 'Deep review waits'}
                            {deep.percent !== null && ` (account at ${deep.percent}%)`}
                        </p>
                    )}
                    {review.state === 'deep_failed' && failure?.kind === 'usage_limit' && <p className="m-0 pl-[26px] text-[12px] text-muted">The shared account hit its limit. The fast review stands.</p>}
                </>
            );
        case 'failed':
            return failure === null ? null : (
                <div className="flex flex-col gap-1.5" data-testid={`review-failure-${number}`} data-kind={failure.kind}>
                    <div className="flex items-start gap-2 text-fail">
                        {failure.kind === 'usage_limit' ? <Gauge size={14} aria-hidden className="mt-0.5 shrink-0" /> : <ScanSearch size={14} aria-hidden className="mt-0.5 shrink-0" />}
                        <span className="min-w-0 flex-1">
                            {failure.kind === 'usage_limit' ? (
                                <>
                                    Shared account at its limit
                                    {failure.resetsAt !== null && <> · resets {clockTime(failure.resetsAt)}</>}
                                </>
                            ) : (
                                failureLine(failure)
                            )}
                        </span>
                    </div>
                    <div className="flex items-center gap-2 pl-[22px]">
                        {review.canRequestReview &&
                            (failure.kind === 'usage_limit' && !hasLimitLifted(failure.resetsAt, now) && failure.resetsAt !== null ? (
                                <RequestReviewButton review={review} threadId={threadId} label="Retry review" disabledLabel={`Retry after ${clockTime(failure.resetsAt)}`} />
                            ) : (
                                <RequestReviewButton review={review} threadId={threadId} label="Retry review" />
                            ))}
                        {failure.kind !== 'usage_limit' && (
                            <a href={review.runLogUrl} className="text-[12px] text-accent-text hover:underline" data-testid={`review-run-log-${number}`}>
                                Run log
                            </a>
                        )}
                    </div>
                </div>
            );
    }
}

function TeammateLine({ teammate }: { teammate: ReviewTeammate }) {
    return (
        <div className="flex min-h-6 items-center gap-2" data-testid={`review-teammate-${teammate.login}`}>
            <PersonAvatar name={teammate.login} initials={initialsOfLogin(teammate.login)} size={18} />
            <span className="min-w-0 truncate text-body">{teammate.login}</span>
            <span className={cn('shrink-0 text-muted', teammate.state === 'changes_requested' && 'text-fail', teammate.state === 'approved' && 'text-ok')}>{teammateText(teammate)}</span>
            {teammate.state === 'requested' ? (
                <Clock size={13} aria-label="Waiting for a review" className="ml-auto shrink-0 text-muted" />
            ) : teammate.openThreads > 0 ? (
                <span className="tnum ml-auto inline-flex min-w-[18px] shrink-0 items-center justify-center rounded-chip bg-panel-2 px-1 text-[11px] font-medium text-body" aria-label={`${teammate.openThreads} open ${teammate.openThreads === 1 ? 'thread' : 'threads'}`}>
                    {teammate.openThreads}
                </span>
            ) : null}
        </div>
    );
}

/** The one next action of a pull request with open review items: Address, or what Yak is doing about them now. */
function AddressLine({ review, threadId, address }: { review: PullRequestReview; threadId: string; address: ReviewAddress }) {
    const entry = address.pullRequests.find((candidate) => candidate.url === review.pullRequest.url);
    const [isSending, setIsSending] = useState(false);

    if (entry === undefined || !entry.canAddress || entry.openItems === 0) {
        return null;
    }

    if (address.isAddressing) {
        return (
            <p className="m-0 flex items-center gap-1.5 border-t border-hair pt-1.5 text-[12px] text-info" data-testid={`review-addressing-${review.pullRequest.number}`}>
                <Spin size={12} />
                Yak is addressing the feedback
            </p>
        );
    }

    return (
        <div className="flex border-t border-hair pt-2">
            <Button
                variant="primary"
                className="h-7 px-2.5 text-[12px]"
                pending={isSending}
                onClick={() => {
                    setIsSending(true);
                    router.post(addressReview.url(threadId), { number: entry.number, repo: entry.repo }, { preserveScroll: true, onFinish: () => setIsSending(false) });
                }}
                data-testid={`review-address-${review.pullRequest.number}`}
            >
                Address {entry.openItems} {entry.openItems === 1 ? 'item' : 'items'}
            </Button>
        </div>
    );
}

/** With many pull requests, one Address covers all of them in one turn. */
function AddressAllButton({ threadId, address }: { threadId: string; address: ReviewAddress }) {
    const total = address.pullRequests.filter((entry) => entry.canAddress).reduce((sum, entry) => sum + entry.openItems, 0);

    if (total === 0) {
        return null;
    }

    return address.isAddressing ? (
        <p className="m-0 mt-2 text-[12px] text-info" data-testid="review-addressing-all">Yak is addressing the feedback</p>
    ) : (
        <Button variant="primary" className="mt-2 h-7 px-2.5 text-[12px]" onClick={() => router.post(addressReview.url(threadId), {}, { preserveScroll: true })} data-testid="review-address-all">
            Address {total} {total === 1 ? 'item' : 'items'}
        </Button>
    );
}

function ReviewCard({ review, threadId, now, address }: { review: PullRequestReview; threadId: string; now: number; address?: ReviewAddress }) {
    const isFailed = review.state === 'failed';

    return (
        <div className={cn('flex flex-col gap-1.5 rounded-card border p-2.5 text-[13px]', isFailed ? 'border-fail/40 bg-fail-soft' : 'border-hair bg-panel')} data-testid={`review-card-${review.pullRequest.number}`}>
            <div className="flex items-center gap-2">
                <span className="tnum shrink-0 font-mono text-[12px] font-medium text-body">#{review.pullRequest.number}</span>
                <span className="min-w-0 flex-1 truncate text-body" title={review.pullRequest.title ?? undefined}>
                    {review.pullRequest.title ?? shortRepo(review.pullRequest.repo)}
                </span>
                {isFailed ? <Badge tone="fail">Stopped</Badge> : <TierBadge review={review} />}
            </div>
            <YakLine review={review} threadId={threadId} now={now} />
            {review.teammates.length > 0 && (
                <div className="flex flex-col gap-0.5 border-t border-hair pt-1.5" data-testid={`review-teammates-${review.pullRequest.number}`}>
                    {review.teammates.map((teammate) => (
                        <TeammateLine key={teammate.login} teammate={teammate} />
                    ))}
                </div>
            )}
            {address !== undefined && <AddressLine review={review} threadId={threadId} address={address} />}
        </div>
    );
}

/** One line for a pull request, for a thread with many of them. */
function ReviewLine({ review }: { review: PullRequestReview }) {
    const tone = stateTone(review);

    return (
        <li className="flex min-h-7 items-center gap-2 text-[13px]" data-testid={`review-line-${review.pullRequest.number}`} data-state={review.state}>
            <span className="tnum shrink-0 font-mono text-[12px] font-medium text-body">#{review.pullRequest.number}</span>
            <span className="min-w-0 flex-1 truncate text-body">{shortRepo(review.pullRequest.repo)}</span>
            <span className={cn('inline-flex h-[18px] shrink-0 items-center gap-1 rounded-pill px-2 text-[11px] font-medium', TONE_PILL[tone])}>
                {tone === 'running' && <Spin size={10} />}
                {stateWord(review)}
            </span>
        </li>
    );
}

/** The Reviews group of the Overview rail: what is true of each pull request's review now. */
export function ReviewsGroup({ thread, reviews }: Pick<PanelProps, 'thread' | 'reviews'>) {
    const rows = reviews?.pullRequests ?? [];
    const isOpeningPullRequest = thread.pullRequestOpening?.state === 'opening' || thread.pullRequestOpening?.state === 'held';
    const needsClock = rows.some((review) => review.state === 'reviewing' || (review.state === 'failed' && review.failure?.kind === 'usage_limit'));
    const now = useNow(needsClock);

    if (reviews !== undefined && rows.length === 0 && !isOpeningPullRequest) {
        return null;
    }

    return (
        <OverviewGroup title="Reviews" testId="overview-reviews" icon={<ScanSearch size={14} aria-hidden className="text-muted" />} aside={<span className="ml-auto text-[12px] font-normal text-muted">latest round</span>}>
            {reviews === undefined ? (
                <div className="flex flex-col gap-2" data-testid="reviews-loading" aria-busy="true">
                    <Skeleton className="h-4 w-1/2" />
                    <Skeleton className="h-6 w-full" />
                    <Skeleton className="h-6 w-5/6" />
                </div>
            ) : rows.length === 0 ? (
                <p className="m-0 text-[12.5px] text-muted" data-testid="reviews-empty">
                    Reviews start when Yak opens a pull request.
                </p>
            ) : rows.length >= COLLAPSE_FROM ? (
                <>
                    <ul className="m-0 flex list-none flex-col gap-0.5 p-0" data-testid="reviews-collapsed">
                        {rows.map((review) => (
                            <ReviewLine key={review.pullRequest.url} review={review} />
                        ))}
                    </ul>
                    {reviews.address !== undefined && <AddressAllButton threadId={thread.id} address={reviews.address} />}
                </>
            ) : (
                <div className="flex flex-col gap-2">
                    {rows.map((review) => (
                        <ReviewCard key={review.pullRequest.url} review={review} threadId={thread.id} now={now} address={reviews?.address} />
                    ))}
                </div>
            )}
        </OverviewGroup>
    );
}
