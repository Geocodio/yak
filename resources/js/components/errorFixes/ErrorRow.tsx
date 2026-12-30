import { Link } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { ThreadStateIcon } from '@/components/shell/ThreadStateIcon';
import { threadLine } from '@/components/shell/threadLine';
import { stateOf } from '@/components/shell/threadStates';
import { PullRequestNumber } from '@/components/threads/board/PullRequestNumber';
import { ClaimButton, useClaimThread } from '@/components/threads/claim/ClaimButton';
import { SMALL_MARK, sourceIcon } from '@/components/threads/threadMarks';
import { pullRequestStatusText } from '@/lib/pullRequests';
import { show } from '@/routes/threads';
import type { ErrorFixRow } from '@/types/shell';
import { KIND_TITLES, ownerWords } from './errorFixes';

/** One error: what it is, what it asks, its pull requests and, at the right edge, who has it. The title opens the thread from anywhere on the row. */
export function ErrorRow({ row }: { row: ErrorFixRow }) {
    const claim = useClaimThread(row.id);
    const line = threadLine(row, false, true);
    const Source = sourceIcon(row.source.key);
    const owner = ownerWords(row.errorOwner);
    // The pull request below says the same.
    const isSaidByPullRequest = !row.isFailed && row.pullRequests.length === 1 && (row.section === 'ready' || row.section === 'done');

    return (
        <li className="relative flex flex-wrap items-start gap-x-3 gap-y-2 border-t border-hair py-3 first:border-t-0 has-[a[data-row]:hover]:bg-panel-2 sm:flex-nowrap sm:px-3" data-testid={`error-${row.id}`}>
            <span className="flex h-5 shrink-0 items-center">
                <ThreadStateIcon state={stateOf(row)} isFailed={row.isFailed} isQueued={row.isQueued === true} />
            </span>
            <div className="min-w-0 flex-1">
                <Link href={show.url(row.id)} className="text-[14px]/5 font-medium text-body [overflow-wrap:anywhere] after:absolute after:inset-0" data-row data-testid={`error-title-${row.id}`}>
                    {row.title}
                </Link>
                {line === null || isSaidByPullRequest ? null : (
                    <p className={cn('mt-0.5 max-w-[110ch] text-[13px]/[18px] [overflow-wrap:anywhere]', line.tone === 'fail' ? 'text-fail' : 'text-muted')}>{line.text}</p>
                )}
                <p className="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-[12px] text-muted">
                    <span className="inline-flex items-center gap-1.5">
                        <Source {...SMALL_MARK} />
                        <span className="sr-only">{KIND_TITLES[row.errorKind]}</span>
                        <span className="font-mono text-[11.5px]">{row.repo}</span>
                    </span>
                    {row.pullRequests.map((pullRequest) => (
                        <span key={pullRequest.url} className="inline-flex items-center gap-1.5">
                            <PullRequestNumber pullRequest={pullRequest} />
                            {pullRequestStatusText(pullRequest)}
                        </span>
                    ))}
                </p>
            </div>
            {owner === null ? null : <span className={cn('ml-auto inline-flex h-5 shrink-0 items-center rounded-pill px-2 text-[11.5px] font-medium', row.errorOwner?.isYou ? 'bg-brand-soft text-brand' : 'bg-panel-2 text-muted')} data-testid={`error-owner-${row.id}`}>{owner}</span>}
            {row.errorOwner === null && row.section !== 'done' ? (
                <span className="relative ml-auto flex shrink-0 items-center gap-2 text-[12px] max-sm:pl-[26px]">
                    {claim.hasFailed ? <span role="alert" className="text-fail">Could not claim</span> : null}
                    <ClaimButton claim={claim} title={row.title} testId={`error-claim-${row.id}`} className="h-7 px-2.5 text-[12px] max-sm:h-9" />
                </span>
            ) : null}
        </li>
    );
}
