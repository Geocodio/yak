import type { PullRequestRow } from '@/types/thread-pull-requests';

/** The row ids in their new order after moving one row a step; unchanged at either end. */
export function moveRow(order: number[], rowId: number, step: -1 | 1): number[] {
    const index = order.indexOf(rowId);
    const target = index + step;

    if (index === -1 || target < 0 || target >= order.length) {
        return order;
    }

    const next = [...order];
    [next[index], next[target]] = [next[target], next[index]];

    return next;
}

const CHECKS_BADGE: Record<string, ChecksBadge> = {
    passing: { label: 'CI passing', tone: 'ok' },
    failing: { label: 'CI failing', tone: 'fail' },
    running: { label: 'CI running', tone: 'info' },
};

type ChecksBadge = { label: string; tone: 'ok' | 'fail' | 'info' | 'neutral' };

/** What CI said about a pull request; null when its repository has no checks. */
export function checksBadge(row: Pick<PullRequestRow, 'ci' | 'hasUnansweredChecks'>): ChecksBadge | null {
    if (row.ci === null) {
        return row.hasUnansweredChecks ? { label: 'No answer from CI', tone: 'fail' } : null;
    }

    return CHECKS_BADGE[row.ci.status] ?? { label: row.ci.status, tone: 'neutral' };
}

/** "2 of 3 CI jobs", or null when no check is known. */
export function checksLabel(passedChecks: number, totalChecks: number): string | null {
    return totalChecks === 0 ? null : `${passedChecks} of ${totalChecks} CI jobs`;
}

export function durationLabel(seconds: number | null): string {
    if (seconds === null) {
        return '';
    }

    return seconds >= 60 ? `${Math.floor(seconds / 60)}m ${String(seconds % 60).padStart(2, '0')}s` : `${seconds}s`;
}
