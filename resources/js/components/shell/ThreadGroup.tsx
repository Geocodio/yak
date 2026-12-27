import { cn } from '@geocodio/console-ui';
import { ChevronRight } from 'lucide-react';
import { ThreadRow } from '@/components/shell/ThreadRow';
import { UnthreadedPullRequestRow } from '@/components/shell/UnthreadedPullRequestRow';
import type { ListGroup } from '@/components/shell/threadStates';
import type { ThreadListRow, ThreadRowDetail } from '@/types/shell';

/** One group of the list under a header that folds it. The count wears the accent only on the groups the badge counts. */
export function ThreadGroup({ group, isCollapsed, onToggle, activeThreadId = null, details, repoName }: { group: ListGroup; isCollapsed: boolean; onToggle: () => void; activeThreadId?: string | null; details: readonly ThreadRowDetail[]; repoName: (slug: string) => string }) {
    const count = group.rows.length + group.pullRequests.length;
    const drawRow = (row: ThreadListRow) => <ThreadRow key={row.id} row={row} active={row.id === activeThreadId} activeThreadId={activeThreadId} isClaimable={group.isClaimable} details={details} repoName={repoName} />;

    return (
        <section className="flex flex-col gap-px" data-testid={`thread-group-${group.slug}`} aria-label={group.title}>
            <h3 data-list-part={`title:${group.key}`}>
                <button
                    type="button"
                    aria-expanded={!isCollapsed}
                    onClick={onToggle}
                    data-testid={`thread-group-toggle-${group.slug}`}
                    className="flex w-full items-center gap-1.5 rounded-control px-2 pb-1 pt-3.5 text-left text-[11.5px] font-medium text-muted hover:text-body focus-visible:text-body focus-visible:outline-none"
                >
                    <ChevronRight size={10} strokeWidth={3} aria-hidden className={cn('shrink-0 transition-transform duration-200 motion-reduce:transition-none', !isCollapsed && 'rotate-90')} />
                    <span className={cn('truncate', group.isMono && 'font-mono text-[11px]')}>{group.title}</span>
                    <span className={cn('tnum rounded-pill px-1.5 text-[10.5px] leading-4', group.isLoud ? 'bg-accent-soft text-accent-text' : 'bg-panel-2 text-muted')} data-testid="thread-group-count">
                        {count}
                    </span>
                </button>
            </h3>
            {isCollapsed ? null : (
                <>
                    {group.parts
                        ? group.parts.map((part) => (
                              <div key={part.key} role="group" aria-label={part.title} className="flex flex-col gap-px" data-testid={`thread-part-${part.key}`}>
                                  <h4 data-list-part={`title:${group.key}/${part.key}`} className={cn('truncate pt-1.5 pr-2 pb-0.5 pl-6 text-[11.5px] text-muted', part.isMono && 'font-mono text-[11px]')}>{part.title}</h4>
                                  {part.rows.map(drawRow)}
                              </div>
                          ))
                        : group.rows.map(drawRow)}
                    {group.pullRequests.map((pullRequest) => (
                        <UnthreadedPullRequestRow key={pullRequest.url} pullRequest={pullRequest} repoName={repoName} />
                    ))}
                </>
            )}
        </section>
    );
}
