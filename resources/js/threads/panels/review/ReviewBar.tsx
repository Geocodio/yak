import { router } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { ChevronDown, CircleAlert, CircleCheck, CircleHelp, Clock, ExternalLink, GitCommitHorizontal, Pause, ScanSearch, Wrench } from 'lucide-react';
import { useMemo, useState } from 'react';
import { usePullRequestFlow } from '@/components/threads/header/merge/PullRequestFlow';
import { useNow } from '@/components/threads/board/useNow';
import { requestReview } from '@/routes/threads';
import { address as addressReview, apply as applyFixes } from '@/routes/threads/reviews';
import type { ThreadReviews } from '@/types/reviews';
import type { ThreadDiffSummary } from '@/types/thread-changes';
import { DecisionCard, pendingSteps } from './DecisionCard';
import { Sentence } from './ReviewParts';
import { barOf, focusOf, phaseOf, viewsOf, type Tone } from './reviewTab';
import type { ReviewPullRequestRef } from './reviewFocus';

const TILE: Record<Tone, string> = { accent: 'bg-accent-soft text-accent-text', info: 'bg-info-soft text-info', ok: 'bg-ok-soft text-ok', warn: 'bg-warn-soft text-warn', fail: 'bg-fail-soft text-fail', muted: 'bg-panel-2 text-muted' };
const TINT: Partial<Record<Tone, string>> = { ok: 'border-ok/30 bg-ok-soft/40', warn: 'border-warn/30 bg-warn-soft/40', fail: 'border-fail/30 bg-fail-soft/40' };

type Props = {
    threadId: string;
    reviews: ThreadReviews | undefined;
    diff: ThreadDiffSummary | null;
    /** Hides "Open review" while the Review tab is in view. */
    isTabOpen: boolean;
    onOpenReview: (pullRequest: ReviewPullRequestRef | null) => void;
    onOpenRange: (pullRequest: ReviewPullRequestRef) => void;
    onOpenFile?: (path: string) => void;
    /** The header menu that merges, when the page shows one; otherwise Merge opens the pull request on GitHub. */
    mergeMenuId: string | null;
    /** False for a viewer who can read the thread but not act in it: the bar says what waits, with no buttons. */
    canDrive?: boolean;
};

/**
 * The thread's review bar, pinned above the composer: one sentence about the review and the one thing to do next
 * (Address, Answer the decisions, Apply, Retry, Merge), or nothing while Yak works. With decisions it opens into the
 * same decision card as the Review tab.
 */
export function ReviewBar({ threadId, reviews, diff, isTabOpen, onOpenReview, onOpenRange, onOpenFile, mergeMenuId, canDrive = true }: Props) {
    const views = useMemo(() => viewsOf(reviews), [reviews]);
    const view = focusOf(views);
    const [isOpen, setIsOpen] = useState(false);
    const [isBusy, setIsBusy] = useState(false);
    const [unticked, setUnticked] = useState<string[]>([]);
    const now = useNow(view?.review.failure?.kind === 'usage_limit');
    const flow = usePullRequestFlow();
    const questions = reviews?.address?.questions ?? null;

    if (view === null) {
        return null;
    }

    const bar = barOf(view, now);
    const phase = phaseOf(view);
    const pullRequest = { number: view.review.pullRequest.number, repo: view.review.pullRequest.repo };
    const isDeciding = isOpen && phase === 'decide' && questions !== null && pendingSteps(questions).length > 0;
    const quickItems = bar.action?.kind === 'apply' ? view.tab.items.filter((item) => item.state === 'open' && item.findingId !== null) : [];
    const ticked = quickItems.filter((item) => !unticked.includes(item.key));
    const others = views.length > 1 && !bar.lead.includes('#') ? ` on #${pullRequest.number}` : '';
    const isFailed = phase === 'stopped' && view.review.failure?.kind !== 'usage_limit';
    const Icon = phase === 'decide' ? CircleHelp : phase === 'working' ? Wrench : phase === 'ready' ? CircleCheck : isFailed ? CircleAlert : phase === 'stopped' || phase === 'held' ? Pause : phase === 'stale' ? GitCommitHorizontal : phase === 'waiting' || phase === 'queued' ? Clock : ScanSearch;
    const lead = canDrive ? bar.lead : bar.lead.replace(/ need(s)? you\.$/, (_, isOne: string | undefined) => (isOne === undefined ? ' are waiting.' : ' is waiting.'));
    const post = (url: string, data: Parameters<typeof router.post>[1] = {}) => {
        setIsBusy(true);
        router.post(url, data, { preserveScroll: true, onFinish: () => setIsBusy(false) });
    };

    const primary = (() => {
        const action = bar.action;

        if (action === null || isDeciding || !canDrive) {
            return null;
        }

        switch (action.kind) {
            case 'address':
                return (
                    <Button variant="primary" pending={isBusy} onClick={() => post(addressReview.url(threadId), views.length > 1 ? {} : pullRequest)} data-testid="review-bar-primary">
                        {views.length > 1 ? `Address ${views.reduce((sum, entry) => sum + entry.addressable, 0)} items` : action.label}
                    </Button>
                );
            case 'answer':
                return (
                    <Button variant="primary" onClick={() => setIsOpen(true)} data-testid="review-bar-primary">
                        {action.label}
                    </Button>
                );
            case 'apply':
                return (
                    <Button variant="primary" pending={isBusy} disabled={ticked.length === 0} onClick={() => post(applyFixes.url([threadId, pullRequest.number]), { findings: ticked.map((item) => item.findingId), repo: pullRequest.repo })} data-testid="review-bar-primary">
                        Apply {ticked.length} {ticked.length === 1 ? 'fix' : 'fixes'}
                    </Button>
                );
            case 'retry':
            case 'review_again':
                return (
                    <Button variant="primary" pending={isBusy} disabled={action.kind === 'retry' && action.disabledUntil !== null} onClick={() => post(requestReview.url(threadId))} data-testid="review-bar-primary">
                        {action.label}
                    </Button>
                );
            case 'merge':
                return mergeMenuId !== null ? (
                    <Button variant="primary" onClick={() => flow.setOpenMenu(mergeMenuId)} data-testid="review-bar-primary">
                        Merge
                    </Button>
                ) : (
                    <a href={view.review.pullRequest.url} target="_blank" rel="noreferrer" className="inline-flex h-8 items-center gap-1.5 rounded-control bg-ok px-3 text-[13px] font-medium text-white hover:opacity-90" data-testid="review-bar-primary">
                        Merge on GitHub
                        <ExternalLink size={12} aria-hidden />
                    </a>
                );
        }
    })();

    return (
        <section className={cn('@container overflow-hidden rounded-card border bg-panel shadow-card', bar.isTinted ? (TINT[bar.tone] ?? 'border-hair-strong') : 'border-hair-strong')} aria-label={`Review of #${pullRequest.number}`} data-testid="review-bar" data-phase={phase}>
            <div className="flex flex-wrap items-center gap-3 p-3">
                <span className={cn('grid size-7 flex-none place-items-center rounded-[8px]', TILE[bar.tone])} aria-hidden>
                    <Icon size={16} />
                </span>
                <div className="min-w-[13rem] flex-1 text-[13.5px] leading-5 text-body" data-testid="review-bar-status">
                    <strong className="font-semibold">{lead.replace(/\.$/, `${others}.`)}</strong> {bar.rest}
                    {(bar.sub !== '' || views.length > 1) && <div className="text-[12.5px] leading-[18px] text-muted">{views.length > 1 ? `${views.length} pull requests in this thread` : bar.sub}</div>}
                </div>
                <div className="ml-auto flex flex-none items-center gap-1.5">
                    {isDeciding && (
                        <button type="button" aria-label="Collapse" onClick={() => setIsOpen(false)} className="grid size-8 cursor-pointer place-items-center rounded-control text-muted hover:bg-panel-2 hover:text-body" data-testid="review-bar-collapse">
                            <ChevronDown size={16} aria-hidden />
                        </button>
                    )}
                    {!isDeciding && !isTabOpen && (
                        <Button variant="tertiary" onClick={() => onOpenReview(pullRequest)} data-testid="review-bar-open-review">
                            Open review
                        </Button>
                    )}
                    {phase === 'stale' && canDrive && (
                        <Button variant="secondary" onClick={() => onOpenRange(pullRequest)} data-testid="review-bar-view-changes">
                            View changes
                        </Button>
                    )}
                    {primary}
                </div>
            </div>
            {quickItems.length > 0 && (
                <div className="border-t border-hair px-3 py-1" data-testid="review-bar-ticks">
                    {quickItems.map((item) => (
                        <label key={item.key} className="flex cursor-pointer items-start gap-2.5 py-1.5 text-[12.5px] text-body" data-testid={`review-bar-tick-${item.key}`}>
                            <input type="checkbox" className="mt-0.5 size-4 cursor-pointer accent-[var(--color-accent)]" checked={!unticked.includes(item.key)} onChange={() => setUnticked((keys) => (keys.includes(item.key) ? keys.filter((key) => key !== item.key) : [...keys, item.key]))} />
                            <span className="min-w-0">
                                <span className="block font-mono text-[11.5px] text-muted">
                                    {item.file?.split('/').pop()}:{item.line}
                                </span>
                                <Sentence text={item.sentence} />
                            </span>
                        </label>
                    ))}
                </div>
            )}
            {isDeciding && questions !== null && (
                <div className="max-h-[440px] overflow-y-auto border-t border-hair">
                    <DecisionCard threadId={threadId} questions={questions} where="bar" diff={diff} onOpenFile={onOpenFile} />
                </div>
            )}
        </section>
    );
}
