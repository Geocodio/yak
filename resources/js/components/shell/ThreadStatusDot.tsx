import { cn } from '@geocodio/console-ui';
import { isPullRequestLive } from '@/lib/pullRequests';
import type { ThreadListRow } from '@/types/shell';

type DotRow = Pick<ThreadListRow, 'status' | 'needsYouReason'> & Partial<Pick<ThreadListRow, 'isFailed' | 'isQueued' | 'pullRequests'>>;

function dotClass(row: DotRow): string {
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

    return row.status !== 'closed' && row.pullRequests?.some(isPullRequestLive) ? 'bg-ok' : 'border border-idle';
}

/** Needs you, failed, working, a pull request to review, or quiet. The line under the title says the same in words. */
export function ThreadStatusDot({ row }: { row: DotRow }) {
    return <span aria-hidden className={cn('inline-block h-2 w-2 shrink-0 rounded-pill', dotClass(row))} data-status={row.status} />;
}
