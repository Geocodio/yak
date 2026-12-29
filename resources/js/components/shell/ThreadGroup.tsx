import { Badge, cn } from '@geocodio/console-ui';
import { ChevronRight } from 'lucide-react';
import { ProjectMark } from '@/components/projects/ProjectMark';
import { ThreadRow } from '@/components/shell/ThreadRow';
import { UnthreadedPullRequestRow } from '@/components/shell/UnthreadedPullRequestRow';
import type { ListGroup } from '@/components/shell/threadStates';
import type { ThreadListRow, ThreadRowDetail } from '@/types/shell';

/** One group of the list under a title that folds it. A folded group still shows the open thread, so the list always says where the person is. */
export function ThreadGroup({ group, isCollapsed, onToggle, hasLine = false, activeThreadId = null, details, repoName, isGroupedByProject = false }: { group: ListGroup; isCollapsed: boolean; onToggle: () => void; /** The first group that asks nothing of the person: a line stands above it. */ hasLine?: boolean; activeThreadId?: string | null; details: readonly ThreadRowDetail[]; repoName: (slug: string) => string; /** The title says the project already, so the rows do not. */ isGroupedByProject?: boolean }) {
    const count = group.rows.length + group.pullRequests.length;
    const drawRow = (row: ThreadListRow) => <ThreadRow key={row.id} row={row} active={row.id === activeThreadId} activeThreadId={activeThreadId} isClaimable={group.isClaimable} details={details} repoName={repoName} hidesProject={isGroupedByProject && group.key.startsWith('project:')} />;
    const isOpen = (row: ThreadListRow) => row.id === activeThreadId || row.children.some((child) => child.id === activeThreadId);

    return (
        <section className="flex flex-col gap-0.5" data-testid={`thread-group-${group.slug}`} aria-label={group.title}>
            <h3 data-list-part={`title:${group.key}`} className={cn(hasLine && 'mt-3 border-t border-hair pt-1.5')}>
                <button
                    type="button"
                    aria-expanded={!isCollapsed}
                    onClick={onToggle}
                    data-testid={`thread-group-toggle-${group.slug}`}
                    className={cn('group/title flex w-full items-baseline gap-1.5 rounded-control px-2.5 text-left text-[12px] font-medium text-muted hover:text-body focus-visible:text-body focus-visible:outline-none', isCollapsed ? 'py-2 hover:bg-panel-2' : 'pt-3.5 pb-[5px]')}
                >
                    {group.project && <ProjectMark tone={group.project.tone} size={14} className="self-center" />}
                    <span className={cn('truncate', group.project && 'font-semibold text-body', group.isMono && 'font-mono text-[11px]')}>{group.title}</span>
                    <span className="tnum font-normal" data-testid="thread-group-count">{count}</span>
                    {group.project?.isClosed && <Badge tone="neutral" className="self-center">Closed</Badge>}
                    {/* An open group shows its arrow only to a pointer or a key that is on it. */}
                    <ChevronRight size={14} aria-hidden className={cn('ml-auto shrink-0 self-center transition-[rotate,opacity] duration-150 motion-reduce:transition-none', !isCollapsed && 'rotate-90 opacity-0 group-hover/title:opacity-100 group-focus-visible/title:opacity-100 pointer-coarse:opacity-100')} />
                </button>
            </h3>
            {isCollapsed ? (
                group.rows.filter(isOpen).map(drawRow)
            ) : (
                <>
                    {group.parts
                        ? group.parts.map((part) => (
                              <div key={part.key} role="group" aria-label={part.title} className="flex flex-col gap-0.5" data-testid={`thread-part-${part.key}`}>
                                  <h4 data-list-part={`title:${group.key}/${part.key}`} className={cn('truncate px-2.5 pt-1.5 pb-0.5 text-[12px] text-muted', part.isMono && 'font-mono text-[11px]')}>{part.title}</h4>
                                  {part.rows.map(drawRow)}
                              </div>
                          ))
                        : group.rows.map(drawRow)}
                    {group.pullRequests.map((pullRequest) => (
                        <UnthreadedPullRequestRow key={pullRequest.url} pullRequest={pullRequest} showsTime={details.includes('time')} repoName={repoName} />
                    ))}
                </>
            )}
        </section>
    );
}
