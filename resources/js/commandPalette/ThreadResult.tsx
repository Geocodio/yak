import { cn } from '@geocodio/console-ui';
import { pullRequestsAtTheEnd } from '@/components/shell/threadLine';
import { ThreadStateIcon } from '@/components/shell/ThreadStateIcon';
import { pullRequestLook } from '@/components/threads/board/PullRequestNumber';
import { formatAgo } from '@/lib/format';
import { resultLine } from './resultLine';
import type { ThreadResult } from './types';

const TONE = { accent: 'text-accent-text', fail: 'text-fail' };

/** The start of a thread's row: the icon of its state, its title, and under it what happens now. */
export function ThreadResultLabel({ thread }: { thread: ThreadResult }) {
    const { listRow } = thread;
    const { state, text, tone } = resultLine(listRow);

    return (
        // The icon stands outside the flow, so that the title sets the baseline that the end of the row lines up with.
        <span className="relative block pl-6">
            <span className="absolute top-0 left-0 flex h-[19px] items-center">
                <ThreadStateIcon state={state} isFailed={listRow.isFailed} isQueued={listRow.isQueued === true} isDusty={listRow.isDusty === true} />
            </span>
            <span className={cn('block truncate leading-[19px]', (state === 'merged' || state === 'closed') && 'text-muted')}>{thread.title}</span>
            <span className={cn('block truncate text-[12px]/[17px]', tone === null ? 'text-muted' : TONE[tone])}>{text}</span>
        </span>
    );
}

/** The end of a thread's row: its pull request and its last activity, and under them the repository. */
export function ThreadResultEnd({ thread }: { thread: ThreadResult }) {
    const { pullRequests } = thread.listRow;
    const look = pullRequests.length === 1 ? pullRequestLook(pullRequests[0]) : null;

    return (
        <span className="flex flex-col items-end">
            <span className="flex h-[19px] items-center gap-2">
                {look !== null ? (
                    <span className={cn('inline-flex items-center gap-1 rounded-chip px-1.5 font-mono text-[11px]/[17px] font-medium', look.tone)}>
                        <look.icon size={11} aria-hidden />#{pullRequests[0].number}
                        <span className="sr-only"> {look.words}</span>
                    </span>
                ) : pullRequests.length > 1 ? (
                    <span>
                        {pullRequestsAtTheEnd(pullRequests)}
                        <span className="sr-only"> of {pullRequests.length} pull requests</span>
                    </span>
                ) : null}
                {thread.lastActivityAt === null ? null : <span className="tnum">{formatAgo(thread.lastActivityAt)}</span>}
            </span>
            <span className="max-w-[40vw] truncate leading-[17px] sm:max-w-[220px]">{thread.repo}</span>
        </span>
    );
}
