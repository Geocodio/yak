import { isPullRequestLive } from '../../lib/pullRequests.ts';
import type { BoardRowState } from '@/types/redesign';
import type { ThreadListRow } from '@/types/shell';

/** The state of a sub-thread in the words of the board, so that its row and its line on the board show the same icon. */
export function subThreadState(row: ThreadListRow): BoardRowState {
    const pullRequest = row.pullRequests.at(-1) ?? null;

    if (pullRequest?.state === 'merged') {
        return 'merged';
    }
    if (row.stackState === 'closed' || row.status === 'closed') {
        return 'closed';
    }
    if (row.needsYouReason !== null && row.needsYouReason !== 'blocked') {
        return 'needs_you';
    }
    if (row.stackState === 'failed' || row.isFailed || row.needsYouReason === 'blocked') {
        return 'failed';
    }
    if (row.stackState === 'working' || row.status === 'running') {
        return 'working';
    }
    if (pullRequest !== null) {
        return pullRequest.ciStatus === 'failing' ? 'failed' : pullRequest.ciStatus === 'pending' ? 'checks' : 'ready';
    }
    if (row.stackState === 'done') {
        return 'done';
    }

    return row.stackState === 'starting' ? 'starting' : 'waiting';
}

const plural = (count: number, one: string): string => `${count} ${one}${count === 1 ? '' : 's'}`;

/** What the family of a main thread does now, in one short sentence; null when the repository says more. */
export function familySentence(row: ThreadListRow): string | null {
    const states = row.children.map(subThreadState);
    const working = states.filter((state) => state === 'working').length;
    const starting = states.filter((state) => state === 'starting').length;

    if (working > 0) {
        return `${plural(working, 'sub-thread')} working`;
    }
    if (starting > 0) {
        return `Starting ${plural(starting, 'sub-thread')}`;
    }
    if (row.pullRequests.length > 1) {
        const live = row.pullRequests.filter(isPullRequestLive).length;

        return live > 0 ? `${plural(live, 'pull request')} to review` : row.pullRequests.every((pullRequest) => pullRequest.state === 'merged') ? 'All merged' : 'Pull requests closed';
    }
    if (states.length > 0 && states.every((state) => state === 'done')) {
        return `${plural(states.length, 'sub-thread')} done`;
    }

    return null;
}
