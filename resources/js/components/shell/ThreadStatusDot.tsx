import { cn } from '@geocodio/console-ui';
import { toneOf, type BoardTone } from '@/components/threads/board/boardWords';
import { isPullRequestLive } from '@/lib/pullRequests';
import type { ThreadListRow } from '@/types/shell';
import { familyState } from './threadRowState';

const TONE: Record<BoardTone, string> = { idle: 'border border-idle', info: 'bg-info', accent: 'bg-accent', ok: 'bg-ok', fail: 'bg-fail', merged: 'bg-merged' };

function dotClass(row: ThreadListRow): string {
    if (row.state !== undefined) {
        return TONE[toneOf(row.state)];
    }
    if (row.needsYouReason !== null && row.needsYouReason !== 'blocked') {
        return 'bg-accent';
    }
    if (row.isQueued === true) {
        return 'border border-dashed border-idle';
    }
    if (row.status === 'blocked' || row.needsYouReason === 'blocked' || row.isFailed === true) {
        return 'bg-fail';
    }
    if (row.status === 'running') {
        return 'bg-info';
    }
    if (row.status === 'waiting_for_repository') {
        return 'border border-dashed border-info';
    }

    if (row.status === 'closed') {
        return TONE.idle;
    }

    const checks = row.pullRequests.filter(isPullRequestLive).map(({ ciStatus }) => ciStatus);

    return TONE[familyState(row)?.tone ?? (checks.length === 0 ? 'idle' : checks.includes('failing') || checks.includes('no_answer') ? 'fail' : checks.includes('pending') ? 'info' : 'ok')];
}

/** A main row whose blue dot means that Yak works on it right now. */
export function isWorking(row: ThreadListRow): boolean {
    return row.state === undefined && row.status === 'running' && dotClass(row) === 'bg-info';
}

/** Needs you, failed, working, a pull request to review, or quiet; a sub-thread has the colour of its state. A working row's dot pulses. The line under the title says the same in words. */
export function ThreadStatusDot({ row }: { row: ThreadListRow }) {
    const dot = <span aria-hidden className={cn('inline-block h-2 w-2 shrink-0 rounded-pill', dotClass(row))} data-status={row.status} />;

    if (!isWorking(row)) {
        return dot;
    }

    return (
        <span aria-hidden className="relative inline-flex h-2 w-2 shrink-0" data-testid="thread-working-dot">
            <span className="thread-working absolute inset-0 rounded-pill bg-info" />
            {dot}
        </span>
    );
}
