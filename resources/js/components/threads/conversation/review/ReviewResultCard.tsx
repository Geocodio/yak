import { cn } from '@geocodio/console-ui';
import { Check, Circle, Loader2, X } from 'lucide-react';
import { useEffect, useLayoutEffect, useRef, useState, type CSSProperties } from 'react';
import { YakHead } from '@/ask/YakHead';
import { StatusButton } from '@/threads/panels/review/ReviewStatusParts';
import { useTellInView } from './cardsInView';
import { cardChecks, cardTitle, threadParts, type CardCheck } from './reviewCard';
import type { ReviewCardState } from './useReviewCards';

/** The outline of the card as a thread of wool that starts and ends behind Yak. Decoration: the words say the same. */
function Thread({ checks, isNew }: { checks: CardCheck[]; isNew: boolean }) {
    const box = useRef<HTMLDivElement>(null);
    const [size, setSize] = useState<{ width: number; height: number } | null>(null);

    // Before the first paint, so a thread that is already there does not flash in.
    useLayoutEffect(() => {
        const element = box.current;

        if (element === null) {
            return;
        }

        const measure = () => setSize({ width: element.offsetWidth, height: element.offsetHeight });
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(element);

        return () => observer.disconnect();
    }, []);

    return (
        <div ref={box} aria-hidden className="pointer-events-none absolute inset-0" data-testid="review-card-thread">
            {size !== null && size.width > 0 && <Outline {...size} checks={checks} isNew={isNew} />}
        </div>
    );
}

function Outline({ width, height, checks, isNew }: { width: number; height: number; checks: CardCheck[]; isNew: boolean }) {
    const outline = `M0 ${height / 2 - 8}V12A12 12 0 0 1 12 0H${width - 12}A12 12 0 0 1 ${width} 12V${height - 12}A12 12 0 0 1 ${width - 12} ${height}H12A12 12 0 0 1 0 ${height - 12}V${height / 2 + 8}`;
    const parts = threadParts(checks);

    return (
        <>
            <svg width={width} height={height} className={cn('review-thread block overflow-visible', isNew && 'review-thread-new')}>
                <path d={outline} className="review-thread-track" />
                {parts.map(({ word, state, from, length }) => (
                    <g key={word} style={{ '--from': from, '--length': length, '--middle': from + length / 2, '--drawn': state === 'done' ? length : 0 } as CSSProperties}>
                        <path d={outline} pathLength={100} className="review-thread-part" data-state={state} />
                        {state === 'running' && <path d={outline} pathLength={100} className="review-thread-running" />}
                        {state === 'failed' && <path d={outline} pathLength={100} className="review-thread-failed" />}
                    </g>
                ))}
            </svg>
            {parts.filter(({ state }) => state === 'failed').map(({ word, from, length }) => (
                <X key={word} size={11} strokeWidth={3} className="absolute top-0 left-0 rounded-full bg-panel text-fail" style={{ offsetPath: `path("${outline}")`, offsetDistance: `${from + length / 2}%`, offsetRotate: '0deg' }} />
            ))}
        </>
    );
}

const MARKS: Record<CardCheck['state'], React.ReactNode> = {
    done: <Check size={13} strokeWidth={2.4} aria-hidden className="text-ok" />,
    running: <Loader2 size={12} strokeWidth={2.4} aria-hidden className="animate-spin motion-reduce:animate-none" />,
    waiting: <Circle size={10} strokeWidth={2.8} aria-hidden />,
    failed: <X size={13} strokeWidth={2.4} aria-hidden className="text-fail" />,
};

/** A card that moves in the conversation mounts again; its thread is drawn only once. */
const drawn = new Set<string>();

/** The newest clean review of a pull request. A thread goes round the card, one part per check, and comes back to Yak once nothing is missing. */
export function ReviewResultCard({ threadId, eventKey, view, isNew, canDrive }: ReviewCardState & { threadId: string; eventKey: string; canDrive: boolean }) {
    const { status } = view;
    const { number, url } = view.review.pullRequest;
    const checks = cardChecks(view);
    const done = checks.filter(({ state }) => state === 'done').length;
    const card = useRef<HTMLElement>(null);
    const [isFirst] = useState(() => isNew && !drawn.has(eventKey));
    const [nods, setNods] = useState({ done, turn: isFirst ? 1 : 0 });
    useTellInView(card, url);

    useEffect(() => {
        drawn.add(eventKey);
    }, [eventKey]);

    if (nods.done !== done) {
        setNods({ done, turn: nods.turn + (done > nods.done ? 1 : 0) });
    }

    return (
        <section ref={card} className="relative my-3 ml-9 flex min-h-[68px] items-center gap-3 rounded-[12px] bg-panel py-2.5 pr-3.5 pl-8" aria-label={`Yak's review of #${number}`} data-testid="review-result-card" data-status={status.key} data-pull-request={number}>
            {/* A merged pull request has no checks left to name; its thread is whole. */}
            <Thread checks={status.key === 'merged' ? [{ word: 'Yak', state: 'done' }] : checks} isNew={isFirst} />
            <YakHead isStill move={nods.turn === 0 ? null : { name: 'tap', turn: nods.turn }} className="absolute top-1/2 left-0 h-[53px] w-10 -translate-1/2 overflow-visible" />
            <div className="min-w-0 flex-1 leading-[1.45]">
                <p className="m-0 truncate text-[13.5px] font-semibold text-body" data-testid="review-card-title">{cardTitle(status.key, number)}</p>
                {checks.length > 0 && (
                    <ul className="m-0 mt-0.5 flex list-none flex-wrap items-center gap-x-2.5 p-0 text-[12px] text-muted" data-testid="review-card-checks">
                        {checks.map(({ word, state }) => (
                            <li key={word} className={cn('flex min-w-0 items-center gap-1', state !== 'running' && state !== 'waiting' && 'text-body', state === 'failed' && 'font-semibold')}>
                                <span className="shrink-0">{MARKS[state]}</span>
                                <span className="truncate">{word}</span>
                                <span className="sr-only">: {state}</span>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
            {status.key === 'ready' && canDrive && <StatusButton threadId={threadId} view={view} isPrimary mergeLabel="Merge" onSelect={() => undefined} onRefusal={() => undefined} testId="review-card-merge" className="review-card-merge h-[30px] w-[62px] shrink-0 p-0 max-sm:h-11" />}
        </section>
    );
}
