import { Badge, cn } from '@geocodio/console-ui';
import { GitBranch } from 'lucide-react';
import { Link } from '@inertiajs/react';
import { PublicRepoHeaderBadge } from '@/threads/PublicRepoHeaderBadge';
import { SourceLink } from '@/components/threads/header/SourceLink';
import { show } from '@/routes/threads';
import { isWithoutRepository, readOnlyRepositories, shownRepository } from '@/threads/workspaceRepository';
import type { ThreadPageData } from '@/types/threads';
import { formatCount } from '@/lib/format';

type Props = {
    /** The thread works in a public repo. */
    isPublicRepo?: boolean;
    thread: ThreadPageData['thread'];
    diffTotals: ThreadPageData['diffTotals'];
    request: ThreadPageData['request'];
    /** The main thread of a sub-thread. */
    parent: { id: string; title: string } | null;
    /** Who works with the sub-thread directly since somebody took it over. */
    takenOver: string | null;
    /** The repositories the thread and its sub-threads work in. */
    repositories: string[];
    /** A long status stands before this line in a narrow header, so the line gives up its room sooner. */
    isShort?: boolean;
    /** Opens the Changes view. */
    onOpenChanges: () => void;
};

/** The sources that say more than "somebody wrote it here". */
export const CHANNEL_SOURCES = ['slack', 'linear', 'sentry', 'github', 'email', 'automation'];

/** The quiet line under the title: what the thread is part of, where it came from, where it works, and what it changed. */
export function ThreadHeaderMeta({ isPublicRepo = false, thread, diffTotals, request, parent, takenOver, repositories, isShort = false, onOpenChanges }: Props) {
    const repository = thread.hasRepository ? shownRepository(thread) : null;
    const hasSeveral = repositories.length > 1;
    const isReadOnly = readOnlyRepositories(thread).length > 0;

    return (
        <div className="mt-0.5 flex min-w-0 items-center gap-3 overflow-hidden text-[12.5px] whitespace-nowrap text-muted" data-testid="thread-header-meta">
            {parent !== null && (
                <span className={cn('min-w-0 shrink truncate', isShort && 'lg:@max-[50rem]:hidden')}>
                    Part of{' '}
                    <Link href={show.url(parent.id)} className="text-muted underline-offset-2 hover:text-body hover:underline" data-testid="thread-breadcrumb-parent">{parent.title}</Link>
                </span>
            )}
            {takenOver !== null && <span className="shrink-0 text-body" data-testid="thread-taken-over">{takenOver}</span>}
            {CHANNEL_SOURCES.includes(request.source.key) && (
                <span className="inline-flex min-w-0 truncate [&_span]:truncate" data-testid="thread-header-source">
                    <SourceLink source={request.source} starterName={request.starter.name} testId="thread-source-link" />
                </span>
            )}
            {thread.canClaim === true && parent === null && <Badge tone="neutral" className="shrink-0 lg:@max-[72rem]:hidden" data-testid="thread-no-owner">No owner</Badge>}
            {thread.ownerName !== undefined && parent === null && <span className="min-w-0 shrink truncate" title={`Owned by ${thread.ownerName}`} data-testid="thread-owner">Owned by {thread.ownerName}</span>}
            {repository === null ? (
                isWithoutRepository(thread) ? (
                    <span className="shrink-0" data-testid="thread-no-repository-pill">No repository</span>
                ) : (
                    <span className="inline-flex shrink-0 items-center rounded-pill bg-warn-soft px-2 text-[12px] font-medium text-warn" data-testid="thread-no-repository-pill">No repository yet</span>
                )
            ) : hasSeveral ? (
                <span className={cn('shrink-0', isShort && 'lg:@max-[50rem]:hidden')} title={repositories.join(', ')} data-testid="thread-header-repositories">{repositories.length} repositories</span>
            ) : (
                <span className={cn('min-w-0 shrink truncate font-mono text-[12px]', parent !== null && (isShort ? 'lg:@max-[70rem]:hidden' : 'lg:@max-[50rem]:hidden'))}>{repository}</span>
            )}
            {isReadOnly && !hasSeveral && <Badge tone="neutral">Read only</Badge>}
            {isPublicRepo && <PublicRepoHeaderBadge />}
            {!hasSeveral && parent === null && thread.branch !== null && (
                <span className="hidden min-w-0 shrink-[2] items-center gap-1.5 md:flex">
                    <GitBranch size={12} className="shrink-0" aria-hidden />
                    <code className="truncate font-mono text-[12px]" data-testid="thread-header-branch">{thread.branch}</code>
                </span>
            )}
            {diffTotals !== null && diffTotals.additions + diffTotals.deletions > 0 && !isReadOnly && (
                <button type="button" onClick={onOpenChanges} title="Review changes" aria-label={`Review changes, ${diffTotals.additions} lines added, ${diffTotals.deletions} removed`} className="inline-flex shrink-0 cursor-pointer gap-1.5 rounded-[5px] px-1.5 py-px font-mono text-[12px] font-medium tabular-nums hover:bg-panel-2" data-testid="thread-header-diff">
                    <span className="text-ok">+{formatCount(diffTotals.additions)}</span>
                    <span className="text-fail">−{formatCount(diffTotals.deletions)}</span>
                </button>
            )}
        </div>
    );
}
