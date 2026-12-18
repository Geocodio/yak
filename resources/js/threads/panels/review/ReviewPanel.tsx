import { cn } from '@geocodio/console-ui';
import { ChevronDown, ChevronLeft, ChevronRight, CircleCheck, Clock, FlaskConical, GitCommitHorizontal, GitPullRequest, Pause, ScanSearch, Wrench, Zap } from 'lucide-react';
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { RichTooltip, TipHint, TipTitle } from '@/components/RichTooltip';
import { YakAvatar } from '@/components/brand/YakAvatar';
import { clockTime } from '@/components/threads/reviews/reviewWords';
import { useElementWidth } from '@/lib/useElementWidth';
import type { PanelProps } from '@/threads/panels';
import type { ReviewTabItem } from '@/types/reviews';
import { DecisionCard } from './DecisionCard';
import { ReviewItemDetail } from './ReviewItemDetail';
import { Sentence, StatusMark, TONE_DOT, TONE_TEXT } from './ReviewParts';
import { countsOf, focusOf, headlineOf, meterOf, phaseOf, queueOf, roundOutcome, roundSentence, statusLineOf, statusOf, timelineOf, viewsOf, yakGroupText, type ReviewView, type TimelineLink, type TimelineNode, type Tone } from './reviewTab';
import { CompareView, ReadyView, RoundView } from './ReviewViews';
import { useReviewFindings } from './useReviewCode';

/** Below this width the queue and the detail stack: the list first, the detail with a back button. */
const STACK_BELOW = 640;

function shortFile(path: string | null): string {
    return path === null ? '' : (path.split('/').pop() ?? path);
}

function HeadlineIcon({ tone, phase }: { tone: Tone; phase: string }) {
    if (tone === 'accent') {
        return <span aria-hidden className="block size-2 rounded-pill bg-accent" />;
    }

    const Icon = phase === 'ready' ? CircleCheck : phase === 'working' ? Wrench : phase === 'stopped' || phase === 'held' ? Pause : phase === 'stale' ? GitCommitHorizontal : phase === 'waiting' ? Clock : ScanSearch;

    return <Icon size={16} aria-hidden className={TONE_TEXT[tone]} />;
}

function Meter({ view }: { view: ReviewView }) {
    const segments = meterOf(view.tab.items);
    const total = view.tab.items.length;

    if (total === 0) {
        return null;
    }

    const color = { settled: 'bg-ok/80', fixing: 'bg-info/75', decide: 'bg-accent', held: 'bg-warn', open: 'bg-panel-2' } as const;
    const tip = (
        <>
            <TipTitle>{total} review {total === 1 ? 'item' : 'items'}</TipTitle>
            <span className="mb-1 block">Yak's findings and teammates' comments</span>
            {segments.map((segment) => (
                <span key={segment.key} className="flex items-center gap-2 text-body">
                    <span aria-hidden className={cn('size-2 rounded-pill', segment.key === 'open' ? 'bg-hair-strong' : color[segment.key])} />
                    <span className="flex-1">{segment.label}</span>
                    <b className="tnum font-semibold">{segment.count}</b>
                </span>
            ))}
        </>
    );

    return (
        <RichTooltip content={tip} side="bottom">
            <button type="button" className="mt-2 block w-full cursor-help rounded py-2 focus-visible:outline-2 focus-visible:outline-accent" aria-label={segments.map((segment) => `${segment.count} ${segment.label.toLowerCase()}`).join(', ')} data-testid="review-meter">
                <span className="flex h-1 gap-0.5">
                    {segments.map((segment) => (
                        <span key={segment.key} className={cn('block h-full rounded-pill transition-[flex-grow] duration-300 motion-reduce:transition-none', color[segment.key])} style={{ flexGrow: segment.count }} />
                    ))}
                </span>
            </button>
        </RichTooltip>
    );
}

const DOT: Record<TimelineNode['dot'], string> = {
    done: 'bg-muted',
    cur: 'bg-body',
    ok: 'bg-ok',
    run: 'bg-info shadow-[0_0_0_3px_color-mix(in_srgb,var(--color-info)_22%,transparent)]',
    warn: 'bg-warn shadow-[0_0_0_3px_color-mix(in_srgb,var(--color-warn)_20%,transparent)]',
    fail: 'bg-fail shadow-[0_0_0_3px_color-mix(in_srgb,var(--color-fail)_18%,transparent)]',
    fut: 'border-[1.5px] border-hair-strong bg-transparent',
};

const LINE: Record<TimelineLink['style'], string> = {
    done: 'bg-hair-strong',
    fut: 'bg-[repeating-linear-gradient(90deg,var(--color-hair-strong)_0_2px,transparent_2px_6px)]',
    prog: 'review-flow bg-[repeating-linear-gradient(90deg,var(--color-info)_0_6px,color-mix(in_srgb,var(--color-info)_25%,transparent)_6px_12px)] bg-[length:24px_2px]',
    warn: 'bg-[repeating-linear-gradient(90deg,var(--color-warn)_0_6px,color-mix(in_srgb,var(--color-warn)_25%,transparent)_6px_12px)]',
};

function Timeline({ view, selected, onSelect }: { view: ReviewView; selected: string | null; onSelect: (select: string) => void }) {
    const [isOpen, setIsOpen] = useState(false);
    const parts = timelineOf(view);

    if (parts.length === 0) {
        return null;
    }

    const rounds = parts.filter((part): part is TimelineNode => part.type === 'node' && part.round !== null);

    return (
        <>
            <div className="-mx-1 flex h-10 items-center gap-1 border-t border-hair">
                <nav aria-label="Review rounds" className="flex h-10 min-w-0 flex-1 items-center overflow-x-auto px-1 [scrollbar-width:none]" data-testid="review-timeline">
                    {parts.map((part) => {
                        if (part.type === 'link') {
                            const line = <i className={cn('block h-0.5 w-full rounded-[2px] not-italic', LINE[part.style], part.compare !== null && 'group-hover:bg-muted')} />;
                            const tip = part.tip === null ? null : (
                                <>
                                    <TipTitle>{part.tip.title}</TipTitle>
                                    {part.tip.sub}
                                    {part.compare !== null && <TipHint>Click to compare</TipHint>}
                                </>
                            );

                            return part.compare !== null ? (
                                <RichTooltip key={part.key} content={tip} side="bottom">
                                    <button type="button" aria-label="Compare rounds" onClick={() => onSelect(`compare:${part.compare?.from}:${part.compare?.to}`)} className="group flex h-7 max-w-24 min-w-4 flex-[1_1_24px] cursor-pointer items-center rounded-[6px] px-0.5 focus-visible:outline-2 focus-visible:outline-accent" data-testid={`review-timeline-compare-${part.compare.to}`}>
                                        {line}
                                    </button>
                                </RichTooltip>
                            ) : tip === null ? (
                                <span key={part.key} aria-hidden className="flex h-7 max-w-24 min-w-4 flex-[1_1_24px] items-center px-0.5">
                                    {line}
                                </span>
                            ) : (
                                <RichTooltip key={part.key} content={tip} side="bottom">
                                    <span tabIndex={0} className="flex h-7 max-w-24 min-w-4 flex-[1_1_24px] items-center rounded-[6px] px-0.5 focus-visible:outline-2 focus-visible:outline-accent" data-testid={`review-timeline-${part.key}`} data-style={part.style}>
                                        {line}
                                    </span>
                                </RichTooltip>
                            );
                        }

                        const round = part.round;
                        const isFuture = round === null && part.dot === 'fut';
                        const node = (
                            <button
                                type="button"
                                aria-current={part.isCurrent ? 'step' : undefined}
                                aria-disabled={round === null || undefined}
                                onClick={round === null ? undefined : () => onSelect(`round:${round.key}`)}
                                className={cn('inline-flex h-7 flex-none items-center gap-2 rounded-[6px] px-2 text-[12.5px] whitespace-nowrap focus-visible:outline-2 focus-visible:outline-accent', round === null ? 'cursor-default' : 'cursor-pointer hover:bg-panel-2 hover:text-body', isFuture ? 'text-faint' : part.isCurrent ? 'font-semibold text-body' : 'text-muted', selected === `round:${part.key}` && 'bg-panel-2 text-body')}
                                data-testid={`review-timeline-${part.key}`}
                                data-dot={part.dot}
                            >
                                <span aria-hidden className={cn('size-2 flex-none rounded-pill', DOT[part.dot])} />
                                {part.label}
                            </button>
                        );

                        return round === null ? (
                            <span key={part.key}>{node}</span>
                        ) : (
                            <RichTooltip
                                key={part.key}
                                side="bottom"
                                content={
                                    <>
                                        <TipTitle>{round.kind === 'deep' ? 'Deep review' : `Round ${round.number}${round.number === 1 ? ' · Fast review' : ' · Follow-up'}`}</TipTitle>
                                        <span className="block text-faint">{[clockTime(round.at), round.sha === null ? null : `at ${round.sha}`].filter(Boolean).join(' · ')}</span>
                                        {roundSentence(round)}
                                        <TipHint>Click to see this round</TipHint>
                                    </>
                                }
                            >
                                {node}
                            </RichTooltip>
                        );
                    })}
                </nav>
                <button type="button" aria-expanded={isOpen} aria-label={isOpen ? 'Hide round details' : 'Show round details'} title="Round details" onClick={() => setIsOpen((open) => !open)} className="grid size-7 flex-none cursor-pointer place-items-center rounded-[6px] text-muted hover:bg-panel-2 hover:text-body" data-testid="review-timeline-expand">
                    <ChevronDown size={14} aria-hidden className={cn('transition-transform motion-reduce:transition-none', isOpen && 'rotate-180')} />
                </button>
            </div>
            {isOpen && (
                <div className="-mx-2 border-t border-hair pt-1 pb-2" data-testid="review-timeline-details">
                    {rounds.map((part) => (
                        <button key={part.key} type="button" onClick={() => onSelect(`round:${part.key}`)} className="grid h-8 w-full cursor-pointer grid-cols-[16px_minmax(0,auto)_1fr_auto] items-center gap-2 rounded-[6px] px-2 text-left text-[12.5px] text-body hover:bg-panel-2" data-testid={`review-timeline-row-${part.key}`}>
                            <span aria-hidden className={cn('size-2 justify-self-center rounded-pill', DOT[part.dot])} />
                            <span className="font-medium whitespace-nowrap">{part.round?.kind === 'deep' ? 'Deep review' : `Round ${part.round?.number}`}</span>
                            <span className="truncate text-muted">{part.round === null ? '' : roundOutcome(part.round)}</span>
                            <span className="tnum text-[11.5px] text-faint">{part.round === null ? '' : clockTime(part.round.at)}</span>
                        </button>
                    ))}
                </div>
            )}
        </>
    );
}

function QueueRow({ item, isQuiet, isSelected, isQuick, onSelect }: { item: ReviewTabItem; isQuiet: boolean; isSelected: boolean; isQuick: boolean; onSelect: () => void }) {
    const status = statusOf(item, isQuick);
    const where = item.file === null ? null : `${shortFile(item.file)}${item.line === null ? '' : `:${item.line}`}`;

    return (
        <button
            type="button"
            onClick={onSelect}
            aria-current={isSelected || undefined}
            className={cn('mx-2 mb-0.5 grid w-[calc(100%-1rem)] cursor-pointer grid-cols-[16px_1fr] items-start gap-x-2 rounded-card border p-2 text-left text-body focus-visible:outline-2 focus-visible:outline-accent', isSelected ? 'border-hair-strong bg-panel shadow-card' : 'border-transparent hover:bg-panel-2')}
            data-testid={`review-item-${item.key}`}
            data-state={item.state}
        >
            <span className={cn('grid place-items-center', isQuiet ? 'h-[18px]' : 'h-5')}>
                <StatusMark mark={status.mark} />
            </span>
            <span className="min-w-0">
                <span className={cn('block overflow-hidden', isQuiet ? 'truncate text-[12.5px] leading-[18px]' : 'line-clamp-2 text-[13.5px] leading-5')}>
                    <Sentence text={item.sentence} />
                </span>
                <span className="block truncate text-[11.5px] leading-4 text-muted">
                    {item.state === 'decide' ? null : <span className={TONE_TEXT[status.tone]}>{status.words}</span>}
                    {item.state !== 'decide' && item.authorLogin !== null && ` · ${item.authorLogin}`}
                    {where !== null && (
                        <>
                            {item.state !== 'decide' && ' · '}
                            <span className="font-mono text-[11px]">{where}</span>
                        </>
                    )}
                </span>
            </span>
        </button>
    );
}

function PullRequestSwitcher({ views, current, onSelect }: { views: ReviewView[]; current: ReviewView; onSelect: (url: string) => void }) {
    if (views.length > 1) {
        return (
            <div role="tablist" aria-label="Pull requests" className="flex min-w-0 flex-1 gap-1 overflow-x-auto [scrollbar-width:none]" data-testid="review-pr-switcher">
                {views.map((view) => {
                    const isOn = view === current;
                    const line = statusLineOf(view);

                    return (
                        <button key={view.review.pullRequest.url} type="button" role="tab" aria-selected={isOn} onClick={() => onSelect(view.review.pullRequest.url)} title={line.words} className={cn('inline-flex h-7 cursor-pointer items-center gap-1.5 rounded-[6px] border px-2.5 text-[12.5px] whitespace-nowrap', isOn ? 'border-hair-strong bg-panel text-body shadow-card' : 'border-transparent text-muted hover:bg-panel-2 hover:text-body')} data-testid={`review-pr-${view.review.pullRequest.number}`}>
                            <span aria-hidden className={cn('size-2 rounded-pill', TONE_DOT[line.tone])} />
                            <span className="font-mono text-[11.5px] font-semibold">#{view.review.pullRequest.number}</span>
                            <span className="@max-[640px]:hidden">{view.review.pullRequest.repo.split('/').pop()}</span>
                        </button>
                    );
                })}
            </div>
        );
    }

    const { review } = current;

    return (
        <>
            <span className="inline-flex h-7 min-w-0 items-center gap-2 rounded-[6px] border border-hair-strong bg-panel px-2.5 text-[12.5px] text-body shadow-card" data-testid="review-pr-switcher">
                <GitPullRequest size={12} aria-hidden className="shrink-0 text-muted" />
                <span className="font-mono text-[11.5px] font-semibold">#{review.pullRequest.number}</span>
                <span className="truncate">{review.pullRequest.title ?? review.pullRequest.repo}</span>
            </span>
            {review.tier !== null && (
                <RichTooltip
                    side="bottom"
                    content={
                        review.tier.level === 'quick' ? (
                            <>
                                <TipTitle>Quick review</TipTitle>Small, low-risk change: one fast round, and the fixes apply in one click.
                            </>
                        ) : (
                            <>
                                <TipTitle>Careful review</TipTitle>
                                {review.tier.reasons.map((reason) => reason.text).join(' ') || 'Deep review proves findings before anyone acts on them.'}
                            </>
                        )
                    }
                >
                    <button type="button" className="inline-flex h-6 cursor-help items-center gap-1 rounded-[6px] px-1.5 text-[12.5px] text-muted hover:bg-panel-2 hover:text-body @max-[640px]:hidden" data-testid="review-tier">
                        {review.tier.level === 'quick' ? <Zap size={12} aria-hidden /> : <FlaskConical size={12} aria-hidden />}
                        {review.tier.level === 'quick' ? 'Quick' : 'Careful'}
                    </button>
                </RichTooltip>
            )}
            <span className="grow" />
        </>
    );
}

/** The item, round or view the detail pane opens on by itself: the first decision, or the ready list once everything is settled. */
function defaultSelection(view: ReviewView): string | null {
    const first = queueOf(view.tab.items).needsYou[0];

    if (first !== undefined) {
        return first.key;
    }

    return phaseOf(view) === 'ready' || phaseOf(view) === 'waiting' ? 'ready' : null;
}

/**
 * The Review tab: one pull request's review at a time. The header says what needs the person, with a thin meter and the
 * round timeline; the queue leads with the decisions and folds everything Yak handles into one row; the detail pane
 * shows the selected item, a round, the commits between two rounds, or the ready-to-merge list.
 */
export function ReviewPanel(props: PanelProps) {
    const { thread, reviews, reviewTarget = null, activeDockId, diff = null, onOpenFile } = props;
    const views = useMemo(() => viewsOf(reviews), [reviews]);
    const [url, setUrl] = useState<string | null>(null);
    const [selection, setSelection] = useState<{ url: string | null; select: string | null }>({ url: null, select: null });
    const [isDetailShown, setIsDetailShown] = useState(false);
    const [isYakOpen, setIsYakOpen] = useState(false);
    const [ref, width] = useElementWidth<HTMLElement>();
    const isStacked = width !== null && width < STACK_BELOW;
    const view = views.find((candidate) => candidate.review.pullRequest.url === url) ?? focusOf(views) ?? views[0] ?? null;
    const pullRequest = view === null ? null : { number: view.review.pullRequest.number, repo: view.review.pullRequest.repo };
    const { findings } = useReviewFindings(thread.id, pullRequest);

    // A link elsewhere on the page asks for a pull request and one thing in it.
    useEffect(() => {
        if (reviewTarget === null) {
            return;
        }
        const target = views.find((candidate) => reviewTarget.pullRequest !== null && candidate.review.pullRequest.number === reviewTarget.pullRequest.number && candidate.review.pullRequest.repo === reviewTarget.pullRequest.repo);
        const targetUrl = target?.review.pullRequest.url ?? url;
        setUrl(targetUrl);
        if (reviewTarget.select !== null) {
            setSelection({ url: targetUrl, select: reviewTarget.select });
            setIsDetailShown(true);
            if (target !== undefined && target.tab.items.some((item) => item.key === reviewTarget.select && item.state !== 'decide')) {
                setIsYakOpen(true);
            }
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- follows each request once, keyed on its id
    }, [reviewTarget?.id]);

    const selected = view === null ? null : selection.url === view.review.pullRequest.url && selection.select !== null ? selection.select : defaultSelection(view);
    const queue = useMemo(() => (view === null ? { needsYou: [], yak: [] } : queueOf(view.tab.items)), [view]);
    const listed = useMemo(() => [...queue.needsYou, ...(isYakOpen ? queue.yak : [])], [queue, isYakOpen]);
    const select = (key: string) => {
        setSelection({ url: view?.review.pullRequest.url ?? null, select: key });
        setIsDetailShown(true);
        if (view?.tab.items.some((item) => item.key === key && item.state !== 'decide')) {
            setIsYakOpen(true);
        }
    };

    // j and k move through the list, Enter opens the selected item, Escape goes back to the list.
    useEffect(() => {
        if (activeDockId !== 'review') {
            return;
        }
        const onKey = (event: KeyboardEvent) => {
            const target = event.target as HTMLElement | null;
            if (event.metaKey || event.ctrlKey || event.altKey || target?.closest('input, textarea, select, [contenteditable="true"]') !== null) {
                return;
            }
            const keys = listed.map((item) => item.key);
            const at = selected === null ? -1 : keys.indexOf(selected);
            if (event.key === 'j' || event.key === 'k') {
                const next = keys[event.key === 'j' ? Math.min(keys.length - 1, at + 1) : Math.max(0, at - 1)];
                if (next !== undefined) {
                    setSelection({ url: view?.review.pullRequest.url ?? null, select: next });
                    document.querySelector(`[data-testid="review-item-${next}"]`)?.scrollIntoView({ block: 'nearest' });
                }
            } else if (event.key === 'Enter' && target === document.body) {
                setIsDetailShown(true);
            } else if (event.key === 'Escape') {
                setIsDetailShown(false);
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [activeDockId, listed, selected, view]);

    if (view === null) {
        return (
            <section className="flex min-h-0 flex-1 items-center justify-center p-8 text-center text-[13px] text-muted" data-testid="review-tab-empty">
                {reviews === undefined ? 'Loading the review…' : 'Reviews start when Yak opens a pull request.'}
            </section>
        );
    }

    const phase = phaseOf(view);
    const headline = headlineOf(view);
    const counts = countsOf(view.tab.items);
    const isQuick = view.review.tier?.level === 'quick';
    const group = yakGroupText(phase, counts);
    const item = view.tab.items.find((candidate) => candidate.key === selected) ?? null;
    const back = (
        <button type="button" onClick={() => setIsDetailShown(false)} className={cn('-ml-2 mb-2 inline-flex h-7 cursor-pointer items-center gap-1 rounded-[6px] px-2 text-[12.5px] text-muted hover:bg-panel-2 hover:text-body', !isStacked && 'hidden')} data-testid="review-back">
            <ChevronLeft size={12} aria-hidden />
            All items
        </button>
    );
    const questions = reviews?.address?.questions ?? null;

    let detail: ReactNode = null;
    if (selected?.startsWith('round:')) {
        detail = <RoundView view={view} roundKey={selected.slice(6)} back={back} onSelect={select} />;
    } else if (selected?.startsWith('compare:')) {
        const [, from, to] = selected.split(':');
        detail = <CompareView view={view} from={from} to={to} back={back} findings={findings} onSelect={select} />;
    } else if (selected === 'ready') {
        detail = <ReadyView view={view} back={back} onSelect={select} />;
    } else if (item !== null && item.state === 'decide' && item.stepId !== null && questions !== null) {
        detail = (
            <div className="flex-1 overflow-y-auto" data-testid={`review-detail-${item.key}`}>
                <div className={cn('px-5 pt-4', !isStacked && 'hidden')}>{back}</div>
                <DecisionCard threadId={thread.id} questions={questions} where="tab" onlyStepId={item.stepId} onSelectStep={(stepId) => { const next = view.tab.items.find((candidate) => candidate.stepId === stepId); if (next !== undefined) { select(next.key); } }} diff={diff} onOpenFile={onOpenFile} />
            </div>
        );
    } else if (item !== null) {
        detail = <ReviewItemDetail {...props} view={view} item={item} finding={findings?.find((finding) => finding.id === item.findingId) ?? null} back={back} />;
    } else {
        detail = <p className="m-auto p-8 text-center text-[13px] text-muted" data-testid="review-detail-empty">{view.tab.items.length === 0 ? 'No review items yet.' : 'Pick an item to see it here.'}</p>;
    }

    return (
        <section ref={ref} className="@container flex min-h-0 min-w-0 flex-1 flex-col bg-app" aria-label="Review" data-testid="review-tab" data-phase={phase}>
            <header className="shrink-0 border-b border-hair bg-panel px-4 pt-4" data-testid="review-tab-header">
                <div className="flex h-7 min-w-0 items-center gap-2">
                    <PullRequestSwitcher views={views} current={view} onSelect={setUrl} />
                    <a href={view.review.pullRequest.url} target="_blank" rel="noreferrer" title="Open on GitHub" aria-label="Open on GitHub" className="grid size-7 flex-none place-items-center rounded-[6px] text-muted hover:bg-panel-2 hover:text-body" data-testid="review-open-github">
                        <GitPullRequest size={14} aria-hidden />
                    </a>
                </div>
                <div className="mt-4 flex items-start gap-2" data-testid="review-headline">
                    <span className="grid size-5 flex-none place-items-center">
                        <HeadlineIcon tone={headline.tone} phase={phase} />
                    </span>
                    <div className="min-w-0">
                        <h2 className="m-0 text-[15px] leading-5 font-semibold tracking-[-0.005em] text-body" data-testid="review-headline-title">{headline.title}</h2>
                        {headline.sub !== '' && <p className="m-0 mt-0.5 text-[12.5px] leading-[18px] text-muted" data-testid="review-headline-sub">{headline.sub}</p>}
                    </div>
                </div>
                <Meter view={view} />
                <Timeline view={view} selected={selected} onSelect={select} />
            </header>
            <div className={cn('grid min-h-0 flex-1', isStacked ? 'grid-cols-1' : 'grid-cols-[minmax(260px,38%)_1fr]')}>
                <div className={cn('min-h-0 overflow-y-auto pt-2 pb-4', !isStacked && 'border-r border-hair', isStacked && isDetailShown && 'hidden')} aria-label="Review items" data-testid="review-queue">
                    {phase !== 'ready' && phase !== 'waiting' && !isQuick && (
                        <>
                            <h3 className="m-0 flex h-8 items-center gap-2 px-4 text-[12.5px] font-semibold text-body">
                                Needs you <span className="tnum font-medium text-muted">{queue.needsYou.length}</span>
                            </h3>
                            {queue.needsYou.length === 0 ? (
                                <p className="mx-4 mt-1 mb-2 grid grid-cols-[16px_1fr] gap-x-2 text-[12.5px] leading-[18px] text-muted" data-testid="review-needs-you-empty">
                                    <CircleCheck size={12} aria-hidden className="mt-0.5 text-ok" />
                                    Nothing needs you.
                                </p>
                            ) : (
                                queue.needsYou.map((entry) => <QueueRow key={entry.key} item={entry} isQuiet={false} isQuick={isQuick} isSelected={entry.key === selected} onSelect={() => select(entry.key)} />)
                            )}
                        </>
                    )}
                    {queue.yak.length > 0 && (
                        <>
                            <button type="button" aria-expanded={isYakOpen || isQuick} onClick={() => setIsYakOpen((open) => !open)} className="mx-2 mt-2 mb-0.5 grid w-[calc(100%-1rem)] cursor-pointer grid-cols-[16px_1fr_auto] items-center gap-x-2 rounded-card border border-hair bg-panel p-2 text-left text-[13.5px] text-body hover:border-hair-strong focus-visible:outline-2 focus-visible:outline-accent" data-testid="review-yak-group">
                                <YakAvatar className="size-4 rounded-[4px]" />
                                <span className="min-w-0">
                                    <span className="block leading-5">{isQuick ? `${queue.yak.length} suggested ${queue.yak.length === 1 ? 'fix' : 'fixes'}` : group.title}</span>
                                    {group.sub !== '' && <span className="block text-[11.5px] leading-4 text-muted">{group.sub}</span>}
                                </span>
                                <span className="inline-flex items-center gap-1 text-[12.5px] text-muted">
                                    {isYakOpen || isQuick ? 'Hide' : 'Show'}
                                    <ChevronRight size={12} aria-hidden className={cn('transition-transform motion-reduce:transition-none', (isYakOpen || isQuick) && 'rotate-90')} />
                                </span>
                            </button>
                            {(isYakOpen || isQuick) && (
                                <div className="mt-1" data-testid="review-yak-list">
                                    {queue.yak.map((entry) => <QueueRow key={entry.key} item={entry} isQuiet isQuick={isQuick} isSelected={entry.key === selected} onSelect={() => select(entry.key)} />)}
                                </div>
                            )}
                        </>
                    )}
                    {(phase === 'ready' || phase === 'waiting') && (
                        <button type="button" onClick={() => select('ready')} className={cn('mx-2 mt-2 grid w-[calc(100%-1rem)] cursor-pointer grid-cols-[16px_1fr] items-center gap-x-2 rounded-card border p-2 text-left text-[13.5px]', selected === 'ready' ? 'border-hair-strong bg-panel shadow-card' : 'border-transparent hover:bg-panel-2')} data-testid="review-ready-row">
                            <StatusMark mark={phase === 'ready' ? 'check' : 'idle'} />
                            {phase === 'ready' ? 'Ready to merge' : 'Before it can merge'}
                        </button>
                    )}
                    {!isStacked && listed.length > 1 && (
                        <p className="m-0 flex items-center gap-1 px-4 pt-4 text-[11.5px] text-faint" data-testid="review-keys">
                            <Kbd>j</Kbd>
                            <Kbd>k</Kbd> move<span className="w-2" />
                            <Kbd>↵</Kbd> open
                        </p>
                    )}
                </div>
                <div className={cn('flex min-h-0 min-w-0 flex-col overflow-hidden bg-panel', isStacked && !isDetailShown && 'hidden')} data-testid="review-detail">
                    {detail}
                </div>
            </div>
        </section>
    );
}

function Kbd({ children }: { children: ReactNode }) {
    return <kbd className="inline-grid h-[18px] min-w-[18px] place-items-center rounded-[4px] border border-b-2 border-hair-strong bg-panel px-1 font-mono text-[11px] text-muted">{children}</kbd>;
}
