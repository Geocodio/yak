import { Link, usePage } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { ChevronRight, Siren } from 'lucide-react';
import { ThreadRow } from '@/components/shell/ThreadRow';
import type { ListGroup } from '@/components/shell/threadStates';
import { errorFixes } from '@/routes';
import type { ErrorFixRow, ThreadRowDetail } from '@/types/shell';

/**
 * The errors that Yak works on, for the whole team. Its name opens the page with all of them, and the arrow unfolds the
 * group here. It stays at the foot of the list, so it is in view however long the list is.
 */
export function ErrorFixGroup({ group, isCollapsed, onToggle, hasLine, activeThreadId, details, repoName, surface }: { group: ListGroup; isCollapsed: boolean; onToggle: () => void; hasLine: boolean; activeThreadId: string | null; details: readonly ThreadRowDetail[]; repoName: (slug: string) => string; /** The colour the list stands on, which covers the rows that scroll behind the group. */ surface: string }) {
    const isPageOpen = usePage().url.split(/[?#]/)[0] === errorFixes.url();
    const rows = group.rows as ErrorFixRow[];
    const quietCount = group.quietCount ?? 0;
    const questions = rows.filter((row) => row.section === 'asks').length;
    // The open thread shows in a folded group too, unless the person's own list has it already.
    const shown = isCollapsed ? rows.filter((row) => row.errorOwner?.isYou !== true && (row.id === activeThreadId || row.children.some((child) => child.id === activeThreadId))) : rows;

    return (
        <section className={cn('flex flex-col gap-0.5', isCollapsed && `sticky bottom-0 z-10 -mb-3 pb-2 ${surface}`)} data-testid="thread-group-error-fixes" aria-label={group.title}>
            <h3 data-list-part={`title:${group.key}`} className={cn('flex items-center text-[12px] font-medium text-muted', hasLine || isCollapsed ? 'mt-1.5 border-t border-hair pt-1.5' : 'pt-2')}>
                <Link
                    href={errorFixes.url()}
                    aria-current={isPageOpen ? 'page' : undefined}
                    className={cn('flex min-h-8 min-w-0 flex-1 items-center gap-1.5 rounded-control px-2.5 hover:bg-panel-2 hover:text-body focus-visible:-outline-offset-2 max-md:min-h-11', isPageOpen && 'bg-brand-soft text-body hover:bg-brand-soft')}
                    data-testid="error-fixes-link"
                >
                    <Siren size={14} className="shrink-0" aria-hidden />
                    <span className="truncate">{group.title}</span>
                    <span className="tnum font-normal" data-testid="thread-group-count">{rows.length}</span>
                    {questions > 0 ? <span className="ml-auto shrink-0 text-accent-text" data-testid="error-fixes-questions">{questions} {questions === 1 ? 'question' : 'questions'}</span> : null}
                </Link>
                <button
                    type="button"
                    aria-label={isCollapsed ? 'Show error fixes here' : 'Fold error fixes'}
                    aria-expanded={!isCollapsed}
                    onClick={onToggle}
                    className="flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-control hover:bg-panel-2 hover:text-body max-md:size-11"
                    data-testid="thread-group-toggle-error-fixes"
                >
                    <ChevronRight size={14} aria-hidden className={cn('transition-[rotate] duration-150 motion-reduce:transition-none', !isCollapsed && 'rotate-90')} />
                </button>
            </h3>
            {shown.map((row) => (
                <ThreadRow key={row.id} row={row} listPart="error" active={row.id === activeThreadId} activeThreadId={activeThreadId} isClaimable={row.errorOwner === null} teamOwner={row.errorOwner} details={details} repoName={repoName} />
            ))}
            {!isCollapsed && quietCount > 0 ? (
                <Link href={`${errorFixes.url()}#nothing-to-merge`} className="flex min-h-7 items-center rounded-control px-2.5 pl-[34px] text-[12px] text-muted hover:bg-panel-2 hover:text-body max-md:min-h-11" data-testid="error-fixes-quiet">
                    {quietCount} with nothing to merge
                </Link>
            ) : null}
        </section>
    );
}
