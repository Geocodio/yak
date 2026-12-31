import { cn } from '@geocodio/console-ui';
import { useEffect, useRef, useState } from 'react';
import { Elapsed, useNow } from '@/components/activity/Elapsed';
import { StepTile } from '@/components/activity/stepIcons';
import { STILL_WORKING_AFTER_MS } from '@/components/async/asyncState';

export type WaitingRowView = { kind: 'queued' | 'waking' | 'thinking' | 'compacting' | 'retrying'; since: string | null; /** What the row says instead of the words of its kind. */ label?: string };

const waitingRowText: Record<WaitingRowView['kind'], { label: string; testId: string }> = {
    queued: { label: 'Sent. Yak reads it at its next step.', testId: 'thread-queued' },
    waking: { label: 'Waking the sandbox', testId: 'thread-waking' },
    thinking: { label: 'Thinking…', testId: 'thread-thinking' },
    retrying: { label: 'Trying again', testId: 'thread-claude-retrying' },
    compacting: { label: 'Compacting conversation…', testId: 'thread-compacting' },
};

/**
 * One row that says what Yak does with the message now. The words change in place and the clock runs on. While the
 * sandbox sleeps the mark lies low; once it is awake the rings rise and a ripple runs along the row.
 */
function WaitingRow({ kind, since, label: ownLabel }: WaitingRowView) {
    const now = useNow();
    const isWaking = kind === 'waking';
    const [firstKind] = useState(kind);
    const [hasSlept, setHasSlept] = useState(isWaking);
    if (isWaking && !hasSlept) {
        setHasSlept(true);
    }
    const isSlow = isWaking && since !== null && now - Date.parse(since) >= STILL_WORKING_AFTER_MS;
    const label = isSlow ? 'Still waking the sandbox' : ownLabel ?? waitingRowText[kind].label;

    return (
        <div className={cn('relative flex min-w-0 items-center gap-[9px] overflow-hidden rounded-lg py-1 pr-2.5 pl-[3px]', kind !== 'queued' && 'bg-accent-soft')} data-asleep={isWaking || undefined} data-testid={waitingRowText[kind].testId}>
            {hasSlept && kind === 'thinking' && <span className="waiting-ripple" aria-hidden="true" data-testid="waiting-ripple" />}
            <StepTile category="thinking" current />
            <span role="status" className="relative min-w-0 flex-1 text-[13px] text-muted">
                <span key={label} className={cn('inline-block', (isSlow || kind !== firstKind) && 'terrain-fade')}>
                    {label}
                </span>
            </span>
            <Elapsed since={since} className={cn('tnum relative text-[12px]', kind === 'queued' ? 'text-faint' : 'font-semibold text-accent-text')} />
        </div>
    );
}

/**
 * Keeps the waiting row mounted while it collapses (280 ms, none under reduced motion), then unmounts it.
 */
export function CollapsingWaitingRow({ waiting }: { waiting: WaitingRowView | null }) {
    const [shown, setShown] = useState(waiting);
    const lastWaiting = useRef(waiting);

    if (waiting !== null) {
        lastWaiting.current = waiting;
    }

    useEffect(() => {
        if (waiting !== null) {
            setShown(waiting);

            return;
        }

        if (shown === null) {
            return;
        }

        const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const timer = window.setTimeout(() => setShown(null), reducedMotion ? 0 : 280);

        return () => window.clearTimeout(timer);
    }, [waiting, shown]);

    const row = waiting ?? (shown === null ? null : lastWaiting.current);

    if (row === null) {
        return null;
    }

    return (
        <div className="waiting-collapse" data-collapsed={waiting === null ? 'true' : undefined}>
            <div className="ml-9 min-h-0 overflow-hidden">
                <WaitingRow {...row} />
            </div>
        </div>
    );
}
