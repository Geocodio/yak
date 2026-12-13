import { cn } from '@geocodio/console-ui';
import { CircleCheck, CircleDashed, CircleEllipsis, CircleMinus, CircleQuestionMark, CircleStop, CircleX, Clock, GitMerge, LoaderCircle, type LucideIcon } from 'lucide-react';
import type { BoardRowState } from '@/types/redesign';
import { toneOf, type BoardTone } from './boardWords';

const ICONS: Record<BoardRowState, LucideIcon> = {
    planned: CircleDashed,
    starting: LoaderCircle,
    waiting: Clock,
    working: LoaderCircle,
    needs_you: CircleQuestionMark,
    checks: CircleEllipsis,
    ready: CircleCheck,
    merged: GitMerge,
    done: CircleCheck,
    closed: CircleMinus,
    stopped: CircleStop,
    failed: CircleX,
};

export const TONE_TEXT: Record<BoardTone, string> = { idle: 'text-muted', info: 'text-info', accent: 'text-accent-text', ok: 'text-ok', fail: 'text-fail', merged: 'text-merged' };

/** The state of a row as an icon; the words for it stand next to it or in the row's name. */
export function StateIcon({ state, size = 17 }: { state: BoardRowState; size?: number }) {
    const Icon = ICONS[state];

    return <Icon size={size} aria-hidden className={cn('shrink-0', TONE_TEXT[toneOf(state)], (state === 'working' || state === 'starting') && 'activity-spin')} />;
}
