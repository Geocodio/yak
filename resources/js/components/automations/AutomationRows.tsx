import { Link } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { ChevronRight, Lock } from 'lucide-react';
import { formatAgo } from '@/lib/format';
import { show } from '@/routes/automations';
import { HerdYak } from './HerdYak';
import { RunStrip } from './RunStrip';
import type { RowGroup } from './listGroups';
import type { ListRow, RowStatus } from './listRows';

const DOT: Record<RowStatus, string> = {
    failing: 'bg-fail',
    running: 'bg-info animate-pulse motion-reduce:animate-none',
    on: 'bg-ok',
    paused: 'bg-warn',
    off: 'bg-transparent shadow-[inset_0_0_0_1.5px_var(--border-strong)]',
    draft: 'bg-transparent shadow-[inset_0_0_0_1.5px_var(--border-strong)]',
};

function Status({ row }: { row: ListRow }) {
    return (
        <span className={cn('inline-flex shrink-0 items-center gap-1.5 text-[12px]', row.status === 'failing' ? 'text-fail' : row.status === 'on' ? 'text-body' : 'text-muted')} data-testid="automation-status">
            <i className={cn('block size-[7px] rounded-full', DOT[row.status])} aria-hidden="true" />
            {row.statusLabel}
        </span>
    );
}

function RowBody({ row }: { row: ListRow }) {
    const sentence = row.where === null ? row.when : `${row.when} in ${row.where}`;

    return (
        <>
            <HerdYak kind={row.yak} className="-my-2 h-[60px] w-[53px] self-center" />
            <span className="min-w-0">
                <span className="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                    <span className="min-w-0 truncate text-[14px] font-medium text-body">{row.name}</span>
                    <Status row={row} />
                    {row.isBuiltIn && <span className="shrink-0 rounded-full bg-panel-2 px-2 py-px text-[11px] font-medium text-muted">Built in</span>}
                    {row.isPrivate && !row.isNameOnly && <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-panel-2 px-2 py-px text-[11px] font-medium text-muted"><Lock size={10} aria-hidden="true" />Only you</span>}
                </span>
                <span className="mt-0.5 block truncate text-[12.5px] text-muted @max-2xl:whitespace-normal @max-2xl:line-clamp-2" title={sentence}>{sentence}</span>
                <span className="mt-1 block text-[12px] text-faint @2xl:hidden">{lastText(row) ?? 'No runs yet'}{row.next !== null && ` · Next ${row.next}`}</span>
            </span>
            <RunStrip runs={row.runs} className="w-[144px] @max-4xl:hidden" />
            <span className="min-w-0 text-[12.5px] @max-2xl:hidden">
                {row.last === null ? <span className="text-faint">No runs yet</span> : (
                    <>
                        <span className="block truncate text-body" title={row.last.headline ?? row.last.label}>{row.last.label}</span>
                        <span className="block truncate text-faint">{formatAgo(row.last.at)}</span>
                    </>
                )}
            </span>
            <span className="min-w-0 text-[12.5px] @max-2xl:hidden">
                {row.next === null ? <span className="text-faint">{row.status === 'draft' ? 'Not on yet' : row.status === 'off' || row.status === 'paused' ? 'Not scheduled' : 'On its schedule'}</span> : <><span className="block text-faint">Next</span><span className="block truncate text-body">{row.next}</span></>}
            </span>
        </>
    );
}

function lastText(row: ListRow): string | null {
    return row.last === null ? null : `${row.last.label}, ${formatAgo(row.last.at)}`;
}

const GRID = 'grid grid-cols-[53px_minmax(0,1fr)] items-center gap-x-2.5 py-3 pl-1.5 pr-9 @2xl:grid-cols-[53px_minmax(0,1fr)_120px_132px] @2xl:gap-x-4 @2xl:pl-2.5 @4xl:grid-cols-[53px_minmax(0,1fr)_144px_120px_132px]';

function Rows({ rows }: { rows: ListRow[] }) {
    return (
        <ul className="divide-y divide-hair" data-testid="automation-group-rows">
            {rows.map((row, index) => (
                <li key={row.key} className="row-enter" style={{ animationDelay: `${Math.min(index, 8) * 30}ms` }} data-testid="automation-row" data-status={row.status}>
                    {row.id === null
                        ? <div className={GRID}><RowBody row={row} /></div>
                        : (
                            <Link
                                href={show.url(row.id)}
                                className={cn(GRID, 'group relative transition-colors duration-150 hover:bg-panel-2/55 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-[var(--accent-edge)] motion-reduce:transition-none')}
                                data-testid="automation-link"
                            >
                                <RowBody row={row} />
                                <ChevronRight size={15} className="absolute top-1/2 right-3.5 -translate-y-1/2 text-faint transition-transform duration-150 group-hover:translate-x-0.5 group-hover:text-muted motion-reduce:transition-none motion-reduce:group-hover:translate-x-0" aria-hidden="true" />
                            </Link>
                        )}
                </li>
            ))}
        </ul>
    );
}

/** The list: custom and built-in automations together, in groups. A row with a page of its own is one link to it. A lone group needs no heading. */
export function AutomationRows({ groups }: { groups: RowGroup[] }) {
    return (
        <div className="@container divide-y divide-hair-strong overflow-hidden rounded-card border border-hair-strong bg-panel shadow-card" data-testid="automation-list">
            {groups.map((group) => (
                <section key={group.key} aria-labelledby={groups.length > 1 ? `automation-group-${group.key}` : undefined} data-testid="automation-group" data-group={group.key}>
                    {groups.length > 1 && (
                        <h3 id={`automation-group-${group.key}`} className="flex items-baseline gap-2 border-b border-hair bg-panel-2/40 px-3.5 py-2 text-[12.5px] font-semibold text-body" data-testid="automation-group-title">
                            {group.title}
                            <span className="tnum font-normal text-faint">{group.rows.length}</span>
                        </h3>
                    )}
                    <Rows rows={group.rows} />
                </section>
            ))}
        </div>
    );
}
