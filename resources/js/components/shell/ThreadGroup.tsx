import { cn } from '@geocodio/console-ui';
import { ChevronRight } from 'lucide-react';
import { ThreadRow } from '@/components/shell/ThreadRow';
import { UnthreadedPullRequestRow } from '@/components/shell/UnthreadedPullRequestRow';
import type { ListGroup } from '@/components/shell/threadStates';

/** One group of the list under a header that folds it. The count wears the accent only on the groups the badge counts. */
export function ThreadGroup({ group, isCollapsed, onToggle, activeThreadId = null }: { group: ListGroup; isCollapsed: boolean; onToggle: () => void; activeThreadId?: string | null }) {
    const count = group.rows.length + group.pullRequests.length;

    return (
        <section className="flex flex-col gap-px" data-testid={`thread-group-${group.slug}`} aria-label={group.title}>
            <h3>
                <button
                    type="button"
                    aria-expanded={!isCollapsed}
                    onClick={onToggle}
                    data-testid={`thread-group-toggle-${group.slug}`}
                    className="flex w-full items-center gap-1.5 rounded-control px-2 pb-1 pt-3.5 text-left text-[11.5px] font-medium text-muted hover:text-body focus-visible:text-body"
                >
                    <ChevronRight size={10} strokeWidth={3} aria-hidden className={cn('shrink-0 transition-transform duration-200 motion-reduce:transition-none', !isCollapsed && 'rotate-90')} />
                    {group.title}
                    <span className={cn('tnum rounded-pill px-1.5 text-[10.5px] leading-4', group.isLoud ? 'bg-accent-soft text-accent-text' : 'bg-panel-2 text-muted')} data-testid="thread-group-count">
                        {count}
                    </span>
                </button>
            </h3>
            {isCollapsed ? null : (
                <>
                    {group.rows.map((row) => (
                        <ThreadRow key={row.id} row={row} active={row.id === activeThreadId} activeThreadId={activeThreadId} isClaimable={group.isClaimable} />
                    ))}
                    {group.pullRequests.map((pullRequest) => (
                        <UnthreadedPullRequestRow key={pullRequest.url} pullRequest={pullRequest} />
                    ))}
                </>
            )}
        </section>
    );
}
