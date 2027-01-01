import { Link } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { ArrowUpRight, Check, ChevronRight, CodeXml, ExternalLink } from 'lucide-react';
import { useId, useState, type ReactNode } from 'react';
import { formatFullTimestamp, formatWhen } from '@/lib/format';
import type { ObservationFact, ObservationFollowUp, ObservationRow, ObservationThread } from '@/types/observations';
import { reasonIcon, sourceMark, THREAD_STATES } from './presentation';
import { clock, followUpWhen, repeatLabel, sourceLinkLabel, type TimelineEntry } from './timeline';
import { Fold } from '@/components/Fold';

const FOLLOW_UPS_SHOWN = 2;

function ThreadState({ thread }: { thread: ObservationThread }) {
    const { label, icon: Icon, ink, pill } = THREAD_STATES[thread.state];
    const number = thread.pullRequest?.number ?? null;

    return (
        <span className={cn('inline-flex h-[22px] items-center gap-1.5 text-[12px] font-medium whitespace-nowrap', ink, pill && `rounded-pill px-2 @2xl:-ml-2 ${pill}`)} data-testid="observation-thread-state">
            <Icon size={12} className="shrink-0" aria-hidden />
            {label}
            {number !== null && <span className="font-normal">#{number}</span>}
        </span>
    );
}

/** The source as a link to the page it came from, or its name when there is none. It stays clickable above the row's own button. */
function SourceLink({ sourceGroup, sourceLabel, url }: { sourceGroup: string; sourceLabel: string; url: string | null }) {
    if (url === null) {
        return <span>{sourceLabel}</span>;
    }

    return (
        <a href={url} target="_blank" rel="noopener noreferrer" className="pointer-events-auto relative z-[1] inline-flex items-center gap-1 text-accent-text hover:underline">
            {sourceLinkLabel(sourceGroup, url, sourceLabel)}
            <ExternalLink size={11} className="shrink-0" aria-hidden />
        </a>
    );
}

function Where({ row }: { row: ObservationRow }) {
    return (
        <>
            <SourceLink sourceGroup={row.sourceGroup} sourceLabel={row.sourceLabel} url={row.referenceUrl} />
            {row.repo !== null && <span className="inline-flex min-w-0 items-center gap-1.5"><CodeXml size={12} className="shrink-0" aria-hidden /><span className="truncate" title={row.repo}>{row.repo}</span></span>}
        </>
    );
}

function FollowUp({ followUp, parent }: { followUp: ObservationFollowUp; parent: ObservationRow }) {
    const when = followUpWhen(followUp.createdAt, parent.createdAt);

    return (
        <li
            className="relative grid grid-cols-[56px_32px_minmax(0,1fr)] items-baseline gap-x-3 py-1 pr-3 text-[12.5px] before:absolute before:top-[13px] before:left-[84px] before:h-px before:w-5 before:bg-hair-strong @max-2xl:grid-cols-[32px_minmax(0,1fr)] @max-2xl:gap-x-2.5 @max-2xl:pr-2 @max-2xl:pl-2 @max-2xl:before:left-[24px] @max-2xl:before:w-[18px]"
            data-testid="observation-follow-up"
        >
            <time dateTime={followUp.createdAt} title={followUp.createdTooltip} className="tnum text-right text-[12px] leading-tight text-muted @max-2xl:hidden">{when}</time>
            <span className="col-start-3 flex min-w-0 items-baseline gap-x-3 @max-2xl:col-start-2">
                <span className="min-w-0 truncate text-muted" title={`${followUp.kindLabel}. ${followUp.why}`}>
                    <time dateTime={followUp.createdAt} title={followUp.createdTooltip} className="tnum mr-1.5 @2xl:hidden">{when}</time>
                    <span className="font-medium text-body">{followUp.kindLabel}.</span> {followUp.why}
                </span>
                <span className="shrink-0 text-[12px] text-muted"><SourceLink sourceGroup={followUp.sourceGroup} sourceLabel={followUp.sourceLabel} url={followUp.referenceUrl} /></span>
            </span>
        </li>
    );
}

/** The times Yak found the same thing again after it opened the thread, under the row that opened it. The newest few show; the rest open in place. */
function FollowUps({ row }: { row: ObservationRow }) {
    const [isExpanded, setIsExpanded] = useState(false);
    const shown = isExpanded ? row.followUps : row.followUps.slice(0, FOLLOW_UPS_SHOWN);
    const hidden = row.followUps.length - shown.length;

    if (row.followUps.length === 0) {
        return null;
    }

    return (
        <ul className="relative -mt-1 pb-2.5 before:absolute before:top-0 before:bottom-[calc(0.625rem+13px)] before:left-[84px] before:w-px before:bg-hair-strong @max-2xl:before:left-[24px]" data-testid="observation-follow-ups">
            {shown.map((followUp) => <FollowUp key={followUp.id} followUp={followUp} parent={row} />)}
            {hidden === 0 && row.followUpTotal > row.followUps.length && (
                <li className="grid grid-cols-[56px_32px_minmax(0,1fr)] gap-x-3 pt-0.5 pr-3 text-[12px] text-muted @max-2xl:grid-cols-[32px_minmax(0,1fr)] @max-2xl:gap-x-2.5 @max-2xl:pl-2" data-testid="observation-follow-ups-older">
                    <span className="col-start-3 @max-2xl:col-start-2">and {row.followUpTotal - row.followUps.length} older</span>
                </li>
            )}
            {hidden > 0 && (
                <li className="grid grid-cols-[56px_32px_minmax(0,1fr)] gap-x-3 pt-0.5 pr-3 @max-2xl:grid-cols-[32px_minmax(0,1fr)] @max-2xl:gap-x-2.5 @max-2xl:pl-2">
                    <button type="button" aria-expanded={false} onClick={() => setIsExpanded(true)} className="col-start-3 cursor-pointer justify-self-start rounded-control text-[12px] text-accent-text hover:underline @max-2xl:col-start-2">
                        Show {hidden + row.followUpTotal - row.followUps.length} more {hidden + row.followUpTotal - row.followUps.length === 1 ? 'follow-up' : 'follow-ups'}
                    </button>
                </li>
            )}
        </ul>
    );
}

/** The checks in the order Yak ran them; the last one is where it stopped, or the thread it opened. */
function Checks({ row }: { row: ObservationRow }) {
    const ReasonIcon = reasonIcon(row.reason);

    return (
        <ol className="flex flex-wrap items-center gap-y-1.5 @max-2xl:flex-col @max-2xl:items-start" data-testid="observation-checks">
            {row.checks.map((check, index) => (
                <li key={check.label} className="flex items-center">
                    {index > 0 && <span className="h-px w-4 bg-hair-strong @max-2xl:hidden" aria-hidden />}
                    <span className={cn(
                        'inline-flex items-center gap-1.5 rounded-pill border px-2.5 py-0.5 text-[12.5px]',
                        check.state === 'passed' && 'border-hair-strong text-muted',
                        check.state === 'stopped' && 'border-hair-strong bg-panel-2 font-medium text-body',
                        check.state === 'acted' && 'border-transparent bg-ok-soft font-medium text-ok',
                    )}>
                        {check.state === 'passed' ? <Check size={12} className="text-ok" aria-label="Passed" /> : check.state === 'acted' ? <ArrowUpRight size={12} aria-hidden /> : <ReasonIcon size={12} aria-label="Stopped here" />}
                        {check.label}
                    </span>
                </li>
            ))}
        </ol>
    );
}

function Fact({ fact }: { fact: ObservationFact }) {
    return (
        <>
            <dt className="text-muted">{fact.label}</dt>
            <dd className="min-w-0 wrap-anywhere">
                {fact.url !== null
                    ? <a href={fact.url} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 text-accent-text hover:underline">{fact.values[0]} <ExternalLink size={11} aria-hidden /></a>
                    : fact.values.map((value) => <div key={value} className={fact.isCode ? 'font-mono text-[12px] leading-5' : undefined}>{value}</div>)}
            </dd>
        </>
    );
}

type Step = { at: string | null; text: ReactNode };

/** The life of the thread so far, oldest first. An entry that opened the thread already gives the finding as its reason. */
function stepsOf(thread: ObservationThread, isFindingShown: boolean): Step[] {
    const number = thread.pullRequest?.number;
    const pullRequest = thread.pullRequest === null ? null : <a href={thread.pullRequest.url} target="_blank" rel="noopener noreferrer" className="text-accent-text hover:underline">{number === null ? 'the pull request' : `#${number}`}</a>;
    const isOver = ['finished', 'failed', 'stopped', 'declined'].includes(thread.state);

    return [
        { at: thread.openedAt, text: 'Opened the thread' },
        ...(thread.finding === null || isFindingShown ? [] : [{ at: null, text: thread.finding }]),
        ...(pullRequest === null ? [] : [{ at: thread.pullRequestOpenedAt, text: <>Opened {pullRequest}</> }]),
        ...(thread.mergedAt === null ? [] : [{ at: thread.mergedAt, text: <>Merged {pullRequest}</> }]),
        ...(thread.state === 'merged' ? [] : [{ at: isOver ? thread.finishedAt : null, text: THREAD_STATES[thread.state].label }]),
    ];
}

function ThreadSteps({ thread, isFindingShown }: { thread: ObservationThread; isFindingShown: boolean }) {
    const steps = stepsOf(thread, isFindingShown);

    return (
        <ol className="flex flex-col" data-testid="observation-thread-steps">
            {steps.map((step, index) => (
                <li key={index} className="relative flex gap-2.5 pb-2 last:pb-0 not-last:before:absolute not-last:before:top-4 not-last:before:-bottom-1 not-last:before:left-[3px] not-last:before:w-px not-last:before:bg-hair-strong">
                    <span className={cn('mt-[7px] size-[7px] shrink-0 rounded-pill', index === steps.length - 1 ? 'bg-accent' : 'bg-idle')} aria-hidden />
                    <span className="min-w-0 wrap-anywhere">
                        {step.at !== null && <time dateTime={step.at} title={formatFullTimestamp(step.at)} className="tnum mr-1.5 text-muted">{formatWhen(step.at)}</time>}
                        {step.text}
                    </span>
                </li>
            ))}
        </ol>
    );
}

const ACTION: Partial<Record<ObservationThread['state'], string>> = { answer: 'Answer in thread', approval: 'Approve in thread' };

function Details({ entry }: { entry: TimelineEntry }) {
    const { latest, rows } = entry;
    const { thread } = latest;
    const button = 'inline-flex h-8 items-center gap-1.5 rounded-control border px-3 text-[12.5px] font-medium max-md:h-10';

    return (
        <div className="space-y-4 pr-4 pb-4 pl-[112px] text-[13px] @max-2xl:pr-3 @max-2xl:pl-[50px]" data-testid="observation-details">
            <section>
                <h3 className="mb-2 text-[12.5px] font-semibold">How Yak decided</h3>
                <Checks row={latest} />
            </section>
            <div className="grid grid-cols-1 gap-x-8 gap-y-4 @4xl:grid-cols-2">
                <section className="min-w-0">
                    <h3 className="mb-2 text-[12.5px] font-semibold">What Yak saw</h3>
                    <dl className="grid grid-cols-[88px_minmax(0,1fr)] gap-x-3 gap-y-1">
                        {rows.length > 1 && (
                            <>
                                <dt className="text-muted">Seen</dt>
                                <dd className="min-w-0">
                                    {new Set(rows.map((row) => row.title)).size === 1
                                        ? <span className="tnum">{rows.map((row) => clock(row.createdAt)).reverse().join(', ')}</span>
                                        : <ul>{rows.map((row) => (
                                            <li key={row.id} className="wrap-anywhere"><span className="tnum mr-1.5 text-muted">{clock(row.createdAt)}</span>{row.referenceUrl === null ? row.title : <a href={row.referenceUrl} target="_blank" rel="noopener noreferrer" className="text-accent-text hover:underline">{row.title}</a>}</li>
                                        ))}</ul>}
                                </dd>
                            </>
                        )}
                        {latest.facts.map((fact) => <Fact key={fact.label} fact={fact} />)}
                        {rows.length === 1 && latest.facts.length === 0 && <dd className="col-span-2 wrap-anywhere">{latest.summary}</dd>}
                    </dl>
                    {latest.error !== null && <pre className="mt-2.5 rounded-control bg-panel-2 px-2.5 py-2 font-mono text-[12px] leading-5 whitespace-pre-wrap wrap-anywhere">{latest.error}</pre>}
                </section>
                {thread !== null && (
                    <section className="min-w-0">
                        <h3 className="mb-2 text-[12.5px] font-semibold">What came of it</h3>
                        <ThreadSteps thread={thread} isFindingShown={latest.outcome === 'acted'} />
                        <div className="mt-3 flex flex-wrap gap-2">
                            {thread.state === 'review' && thread.pullRequest !== null && (
                                <a href={thread.pullRequest.url} target="_blank" rel="noopener noreferrer" className={cn(button, 'border-transparent bg-accent text-accent-ink')}>Review the pull request</a>
                            )}
                            {thread.url !== null && (
                                <Link href={thread.url} className={cn(button, ACTION[thread.state] ? 'border-transparent bg-accent text-accent-ink' : 'border-hair-strong bg-panel hover:bg-panel-2')} data-testid="observation-open-thread">{ACTION[thread.state] ?? 'Open thread'}</Link>
                            )}
                        </div>
                    </section>
                )}
            </div>
        </div>
    );
}

/**
 * One decision on the timeline. The circle carries the mark of its source: filled in the source's colour where Yak opened
 * a thread, dashed and grey where it took no action. A button under the row opens it, so the links above it stay links.
 */
export function ObservationEntry({ entry, isOpen, onToggle, className }: { entry: TimelineEntry; isOpen: boolean; onToggle: () => void; className?: string }) {
    const { latest } = entry;
    const isActed = latest.outcome === 'acted';
    const mark = sourceMark(latest);
    const repeats = repeatLabel(entry);
    const detailsId = useId();
    const time = <time dateTime={latest.createdAt} title={formatFullTimestamp(latest.createdAt)}>{clock(latest.createdAt)}</time>;

    return (
        <li className={cn('relative rounded-card', isOpen && 'my-1.5 bg-panel shadow-card ring-1 ring-hair-strong', className)} data-testid="observation-row">
            <div className={cn('group relative rounded-card', !isOpen && 'hover:bg-panel-2/60')}>
                <button
                    type="button"
                    aria-label={latest.title}
                    aria-expanded={isOpen}
                    aria-controls={detailsId}
                    onClick={onToggle}
                    className="absolute inset-0 size-full cursor-pointer rounded-card"
                />
                <div className="pointer-events-none relative grid grid-cols-[56px_32px_minmax(0,1fr)_190px_14px] items-start gap-x-3 py-2.5 pr-3 @max-2xl:grid-cols-[32px_minmax(0,1fr)_14px] @max-2xl:gap-x-2.5 @max-2xl:pr-2 @max-2xl:pl-2 @6xl:grid-cols-[56px_32px_minmax(0,1fr)_230px_200px_14px]">
                    <span className="tnum text-right text-[12px] leading-8 text-muted @max-2xl:hidden">{time}</span>
                    <span className={cn('relative z-[1] grid size-8 place-items-center rounded-pill', isActed ? mark.fill : 'border-[1.5px] border-dashed border-hair-strong bg-app text-muted')} data-testid="observation-mark">
                        <mark.icon size={16} aria-hidden />
                    </span>
                    <span className="min-w-0 pt-1">
                        <span className="block text-[14px] leading-[21px] font-medium wrap-anywhere">
                            <span className="line-clamp-2 inline">{latest.title}</span>
                            {repeats !== null && <span className="ml-1.5 text-[12.5px] font-normal whitespace-nowrap text-muted" data-testid="observation-repeats">{repeats}</span>}
                        </span>
                        <span className="mt-0.5 block text-[13px] text-muted wrap-anywhere"><span className={cn('font-medium', isActed ? 'text-ok' : 'text-body')}>{latest.kindLabel}.</span> {latest.why}</span>
                        <span className="mt-1 flex min-w-0 flex-wrap gap-x-3 gap-y-1 text-[12px] text-muted @6xl:hidden"><span className="tnum @2xl:hidden">{time}</span><Where row={latest} /></span>
                    </span>
                    <span className="hidden min-w-0 items-center gap-3 pt-[5px] text-[12.5px] text-muted @6xl:flex"><Where row={latest} /></span>
                    <span className="pt-1 @max-2xl:col-start-2 @max-2xl:row-start-2 @max-2xl:empty:hidden">{latest.thread !== null && <ThreadState thread={latest.thread} />}</span>
                    <ChevronRight size={14} aria-hidden className={cn('mt-2 text-faint transition duration-150 motion-reduce:transition-none @max-2xl:col-start-3 @max-2xl:row-start-1', isOpen ? 'rotate-90' : 'md:opacity-0 md:group-hover:opacity-100 md:group-has-focus-visible:opacity-100')} />
                </div>
            </div>
            <FollowUps row={latest} />
            <div id={detailsId}><Fold isOpen={isOpen}><Details entry={entry} /></Fold></div>
        </li>
    );
}
