import { cn } from '@geocodio/console-ui';
import { useEffect, useState } from 'react';
import { NO_OWNER_LABEL, STATE_LABELS } from '@/components/shell/threadStates';
import type { ViewerState } from '@/types/shell';

type Shape = 'dot' | 'alert' | 'eye' | 'ready' | 'turn' | 'laptop' | 'working' | 'queued' | 'checks' | 'people' | 'merged' | 'closed' | 'pull_request';

const COLOR: Record<Shape, string> = {
    dot: 'text-accent',
    alert: 'text-fail',
    eye: 'text-accent',
    ready: 'text-ok',
    turn: 'text-accent',
    laptop: 'text-brand',
    working: 'text-info',
    queued: 'text-idle',
    checks: 'text-warn',
    people: 'text-brand',
    merged: 'text-merged',
    closed: 'text-idle',
    pull_request: 'text-idle',
};

/** Lucide's line icons, drawn on their 24 px grid at a stroke that reads at 14 px. */
const LINE = { width: 14, height: 14, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 2.2, strokeLinecap: 'round', strokeLinejoin: 'round' } as const;

function Glyph({ shape }: { shape: Shape }) {
    switch (shape) {
        case 'dot':
            return <svg width="14" height="14" viewBox="0 0 14 14"><circle cx="7" cy="7" r="4.5" fill="currentColor" /></svg>;
        case 'alert':
            return (
                <svg width="14" height="14" viewBox="0 0 14 14">
                    <circle cx="7" cy="7" r="6" fill="currentColor" />
                    <path d="M7 3.9v3.6" stroke="var(--panel)" strokeWidth="1.6" strokeLinecap="round" />
                    <circle cx="7" cy="9.85" r=".95" fill="var(--panel)" />
                </svg>
            );
        case 'eye':
            return (
                <svg {...LINE}>
                    <path d="M2.06 12.35a1 1 0 0 1 0-.7 10.75 10.75 0 0 1 19.88 0 1 1 0 0 1 0 .7 10.75 10.75 0 0 1-19.88 0" />
                    <circle cx="12" cy="12" r="3" />
                </svg>
            );
        case 'ready':
            return (
                <svg width="14" height="14" viewBox="0 0 14 14">
                    <circle cx="7" cy="7" r="6" fill="currentColor" />
                    <path d="M4.3 7.2 6.1 9l3.6-3.8" fill="none" stroke="var(--panel)" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
                </svg>
            );
        case 'turn':
            return (
                <svg width="14" height="14" viewBox="0 0 14 14">
                    <circle cx="7" cy="7" r="5.25" fill="none" stroke="currentColor" strokeWidth="1.5" />
                    <circle cx="7" cy="7" r="2.1" fill="currentColor" />
                </svg>
            );
        case 'laptop':
            return (
                <svg {...LINE}>
                    <rect x="4" y="4" width="16" height="12" rx="2" />
                    <path d="M2 20h20" />
                </svg>
            );
        case 'working':
            return (
                <svg width="14" height="14" viewBox="0 0 14 14">
                    <circle cx="7" cy="7" r="5.25" fill="none" stroke="currentColor" strokeOpacity=".2" strokeWidth="1.75" />
                    <circle className="state-icon-spin" cx="7" cy="7" r="5.25" fill="none" stroke="currentColor" strokeWidth="1.75" strokeLinecap="round" strokeDasharray="9 24" />
                </svg>
            );
        case 'queued':
            return (
                <svg width="14" height="14" viewBox="0 0 14 14">
                    <circle className="state-icon-crawl" cx="7" cy="7" r="5.25" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeDasharray="1.6 2.52" />
                </svg>
            );
        case 'checks':
            return (
                <svg width="14" height="14" viewBox="0 0 14 14">
                    <circle cx="7" cy="7" r="5.25" fill="none" stroke="currentColor" strokeOpacity=".35" strokeWidth="1.5" />
                    <g className="state-icon-orbit">
                        <circle cx="7" cy="1.75" r="2" fill="currentColor" />
                    </g>
                </svg>
            );
        case 'people':
            return (
                <svg {...LINE}>
                    <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
                    <circle cx="9" cy="7" r="4" />
                    <path d="M22 21v-2a4 4 0 0 0-3-3.87" />
                    <path d="M16 3.13a4 4 0 0 1 0 7.75" />
                </svg>
            );
        case 'merged':
            return (
                <svg {...LINE} strokeWidth={2.3}>
                    <circle cx="18" cy="18" r="3" />
                    <circle cx="6" cy="6" r="3" />
                    <path d="M6 21V9a9 9 0 0 0 9 9" />
                </svg>
            );
        case 'closed':
            return (
                <svg width="14" height="14" viewBox="0 0 14 14">
                    <circle cx="7" cy="7" r="5.25" fill="none" stroke="currentColor" strokeWidth="1.5" />
                    <path d="M4.6 7h4.8" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" />
                </svg>
            );
        case 'pull_request':
            return (
                <svg {...LINE}>
                    <circle cx="18" cy="18" r="3" />
                    <circle cx="6" cy="6" r="3" />
                    <path d="M13 6h3a2 2 0 0 1 2 2v7" />
                    <line x1="6" y1="9" x2="6" y2="21" />
                </svg>
            );
    }
}

function shapeOf(state: ViewerState, isFailed: boolean, isQueued: boolean): Shape {
    switch (state) {
        case 'needs_you':
            return isFailed ? 'alert' : 'dot';
        case 'review_for_you':
            return 'eye';
        case 'ready_to_merge':
            return 'ready';
        case 'your_turn':
            return 'turn';
        case 'teleported':
            return 'laptop';
        case 'working':
            return isQueued ? 'queued' : 'working';
        case 'checks_running':
            return 'checks';
        case 'waiting_on_others':
            return 'people';
        case 'merged':
            return 'merged';
        case 'closed':
            return 'closed';
    }
}

/** What each row showed last, so a row that moves to another group, and mounts again there, still animates its change. */
const shown = new Map<string, string>();

/** True once the row with this id shows another value than it showed before, until `settle` is called. */
function useChange(id: string | undefined, value: string): [boolean, () => void] {
    const [isChanged, setIsChanged] = useState(false);

    useEffect(() => {
        if (id === undefined) {
            return;
        }
        const before = shown.get(id);
        shown.set(id, value);
        if (before !== undefined && before !== value) {
            setIsChanged(true);
        }
    }, [id, value]);

    return [isChanged, () => setIsChanged(false)];
}

/**
 * The 14 px icon of a thread's state for the viewer: one shape per state, so a glance at the list reads it without
 * colour. Needs you pings, work spins, checks orbit; a change of state cross-fades the icon, and Merged pops once when
 * it arrives. A dusty row keeps the shape in grey. Every motion stops under reduced motion.
 */
export function ThreadStateIcon({ id, state, isFailed = false, isQueued = false, isDusty = false, isClaimable = false }: { id?: string; state: ViewerState | 'pull_request'; isFailed?: boolean; isQueued?: boolean; isDusty?: boolean; isClaimable?: boolean }) {
    const shape = state === 'pull_request' ? 'pull_request' : shapeOf(state, isFailed, isQueued);
    const label = isClaimable ? NO_OWNER_LABEL : state === 'pull_request' ? 'Pull request without a thread' : state === 'working' && isQueued ? 'Queued' : state === 'needs_you' && isFailed ? 'Needs you: failed' : STATE_LABELS[state];
    const [isChanged, settle] = useChange(id === undefined ? undefined : `icon:${id}`, shape);
    const arrival = isChanged ? (shape === 'merged' ? 'pop' : 'fade') : null;

    return (
        <span
            role="img"
            aria-label={isDusty ? `${label}, idle` : label}
            data-state={state}
            data-testid="thread-state-icon"
            className={cn(
                'state-icon',
                COLOR[shape],
                shape === 'dot' && !isDusty && 'state-icon-ping',
                isDusty && 'state-icon-dust',
                arrival === 'pop' && 'state-icon-pop',
                arrival === 'fade' && 'state-icon-fade',
            )}
            onAnimationEnd={(event) => event.target === event.currentTarget && settle()}
        >
            <Glyph key={shape} shape={shape} />
        </span>
    );
}
