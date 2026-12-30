import { Popover } from '@base-ui/react/popover';
import { Badge, Button, cn } from '@geocodio/console-ui';
import { Check, Loader2, Plus, Search, SquareCheck, type LucideIcon } from 'lucide-react';
import { useEffect, useId, useRef, useState, type KeyboardEvent, type ReactNode, type RefObject } from 'react';
import { ProjectMark } from '@/components/projects/ProjectMark';
import { groupProjects } from '@/components/projects/projectSearch';
import { useProjectList } from '@/components/projects/useProjectList';
import type { LinearProjectRow, ProjectRef } from '@/types/projects';

/** The rows one search shows. A longer list asks for one more word instead of a long scroll. */
const MAX_ROWS = 40;

export type ProjectMenuAction = { key: string; label: string; detail?: string; icon: LucideIcon; onSelect: () => void };

type Row = { key: string; label: string; detail?: string; mark: ReactNode; end?: ReactNode; isCurrent?: boolean; hasLine?: boolean; onSelect: () => void };

type Props = {
    /** The accessible name, such as "Move to another project". */
    label: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** The button that opens it. Without one it stands under `anchor`. */
    trigger?: ReactNode;
    anchor?: RefObject<HTMLElement | null>;
    align?: 'start' | 'end';
    currentId?: string | null;
    /** The projects that stand there before the first letter. */
    yourIds: string[];
    /** Absent where the menu only picks a project in Linear. */
    onPick?: (project: ProjectRef) => void;
    /** Absent where a project that is only in Linear cannot be picked. */
    onPickLinear?: (project: LinearProjectRow) => void;
    /** Makes a project with the name that was typed and that no project has. */
    onCreate?: (name: string) => void;
    actions?: ProjectMenuAction[];
};

/** Your projects first, then a search over all projects in Yak and in Linear. The arrow keys move, Enter picks, Escape closes. */
export function ProjectMenu({ label, open, onOpenChange, trigger, anchor, align = 'start', ...content }: Props) {
    const input = useRef<HTMLInputElement>(null);

    return (
        <Popover.Root open={open} onOpenChange={onOpenChange}>
            {trigger}
            <Popover.Portal>
                <Popover.Positioner align={align} anchor={anchor} sideOffset={6} collisionPadding={12} className="z-50 outline-none">
                    <Popover.Popup initialFocus={input} aria-label={label} className="ui-floating flex max-h-[min(440px,var(--available-height))] w-[min(320px,calc(100vw-24px))] flex-col overflow-hidden rounded-card border border-hair bg-panel shadow-overlay outline-none" data-testid="project-menu">
                        <ProjectMenuContent {...content} label={label} input={input} onDone={() => onOpenChange(false)} />
                    </Popover.Popup>
                </Popover.Positioner>
            </Popover.Portal>
        </Popover.Root>
    );
}

function ProjectMenuContent({ label, input, currentId = null, yourIds, onPick, onPickLinear, onCreate, actions = [], onDone }: Omit<Props, 'open' | 'onOpenChange' | 'trigger' | 'anchor' | 'align'> & { input: RefObject<HTMLInputElement | null>; onDone: () => void }) {
    const { list, hasFailed, retry } = useProjectList(true);
    const [search, setSearch] = useState('');
    const [activeIndex, setActiveIndex] = useState(0);
    const listElement = useRef<HTMLDivElement>(null);
    const listId = useId();
    const isSearching = search.trim() !== '';
    const groups = groupProjects(list?.projects ?? [], list?.linear?.data ?? [], yourIds, search);
    const own = groups.yours.length > 0 || isSearching ? groups.yours : groups.team;
    const shown = onPick === undefined ? [] : isSearching ? [...groups.yours, ...groups.team, ...groups.closed] : own;
    const linear = onPickLinear !== undefined && (isSearching || onPick === undefined) ? groups.onlyInLinear : [];

    const rows: Row[] = [
        ...shown.map((project): Row => ({
            key: project.id,
            label: project.name,
            mark: <ProjectMark tone={project.tone} />,
            end: project.isClosed ? <Badge tone="neutral">Closed</Badge> : project.linearNumber === null ? null : <span className="font-mono text-[11.5px] text-muted">{project.linearNumber}</span>,
            isCurrent: project.id === currentId,
            onSelect: () => onPick?.(project),
        })),
        ...linear.map((project): Row => ({
            key: `linear:${project.id}`,
            label: project.name,
            mark: <SquareCheck size={15} className="shrink-0 text-muted" aria-hidden />,
            end: onPick === undefined ? null : <span className="text-[11.5px] text-muted">In Linear</span>,
            onSelect: () => onPickLinear?.(project),
        })),
    ].slice(0, MAX_ROWS);
    const extra: Row[] = isSearching
        ? onCreate !== undefined && !groups.hasExactName && list !== null
            ? [{ key: 'create', label: `New project "${search.trim()}"`, mark: <Plus size={15} className="shrink-0 text-muted" aria-hidden />, hasLine: rows.length > 0, onSelect: () => onCreate(search.trim()) }]
            : []
        : actions.map((action) => ({ key: action.key, label: action.label, detail: action.detail, mark: <action.icon size={15} className="shrink-0 text-muted" aria-hidden />, hasLine: true, onSelect: action.onSelect }));
    const all = [...rows, ...extra];
    const active = Math.min(activeIndex, Math.max(all.length - 1, 0));

    useEffect(() => {
        listElement.current?.querySelector(`[data-index="${active}"]`)?.scrollIntoView({ block: 'nearest' });
    }, [active]);

    const select = (row: Row) => {
        onDone();
        if (row.isCurrent !== true) {
            row.onSelect();
        }
    };
    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            setActiveIndex(all.length === 0 ? 0 : (active + (event.key === 'ArrowDown' ? 1 : -1) + all.length) % all.length);
        } else if (event.key === 'Enter') {
            event.preventDefault();
            if (all[active] !== undefined) {
                select(all[active]);
            }
        }
    };
    const isLinearLoading = onPickLinear !== undefined && list?.linear?.data === null && list.linear.state !== 'unreachable';
    const isLinearDown = onPickLinear !== undefined && list?.linear?.state === 'unreachable';

    return (
        <>
            <label className="flex shrink-0 items-center gap-2 border-b border-hair px-3 py-2.5 text-muted">
                <Search size={14} className="shrink-0" aria-hidden />
                <input
                    ref={input}
                    role="combobox"
                    aria-expanded="true"
                    aria-controls={listId}
                    aria-autocomplete="list"
                    aria-activedescendant={all.length > 0 ? `${listId}-${active}` : undefined}
                    aria-label={onPick === undefined ? 'Search the projects in Linear' : 'Search all projects'}
                    placeholder={onPick === undefined ? 'Search the projects in Linear' : 'Search all projects'}
                    value={search}
                    maxLength={100}
                    onChange={(event) => { setSearch(event.target.value); setActiveIndex(0); }}
                    onKeyDown={onKeyDown}
                    autoComplete="off"
                    spellCheck={false}
                    className="min-w-0 flex-1 border-0 bg-transparent text-[13.5px] text-body outline-none placeholder:text-muted max-sm:text-[16px]"
                    data-testid="project-menu-search"
                />
            </label>
            <div ref={listElement} id={listId} role="listbox" aria-label={label} className="min-h-0 overflow-y-auto overscroll-contain p-1">
                {all.map((row, index) => (
                    <div
                        key={row.key}
                        id={`${listId}-${index}`}
                        data-index={index}
                        role="option"
                        aria-selected={row.isCurrent === true}
                        onMouseMove={() => setActiveIndex(index)}
                        // The search keeps the focus, so the next arrow key goes on from here.
                        onMouseDown={(event) => event.preventDefault()}
                        onClick={() => select(row)}
                        className={cn('flex min-h-8 cursor-pointer items-center gap-2.5 rounded-control px-2.5 py-1.5 text-[13px] text-body max-sm:min-h-11', index === active && 'bg-panel-2', row.hasLine && index > 0 && 'mt-1 shadow-[0_-2.5px_0_-2px_var(--border)]')}
                        data-testid={`project-menu-row-${row.key}`}
                    >
                        {row.mark}
                        <span className="min-w-0 flex-1">
                            <span className="block truncate">{row.label}</span>
                            {row.detail !== undefined && <span className="block text-[12px] text-muted">{row.detail}</span>}
                        </span>
                        {row.end}
                        {row.isCurrent && <Check size={14} className="shrink-0 text-muted" aria-label="The project of now" />}
                    </div>
                ))}
            </div>
            <div className="shrink-0 px-3.5 pb-2.5 text-[12.5px] text-muted empty:hidden" role="status">
                {hasFailed ? (
                    <span className="flex items-center justify-between gap-2 pt-2">Could not load the projects.<Button variant="secondary" onClick={retry}>Try again</Button></span>
                ) : list === null || (isLinearLoading && all.length === 0) ? (
                    <span className="flex items-center gap-2 pt-2"><Loader2 size={13} className="animate-spin motion-reduce:animate-none" aria-hidden />{list === null ? 'Loading your projects' : 'Asking Linear'}</span>
                ) : isLinearDown ? (
                    <span className="flex items-center justify-between gap-2 border-t border-hair pt-2.5">Linear does not answer.<Button variant="secondary" onClick={retry}>Try again</Button></span>
                ) : rows.length === 0 && (isSearching || onPick === undefined) ? (
                    <span className="block pt-2">{isSearching ? `No project matches "${search.trim()}"` : 'Every project in Linear is in Yak already.'}</span>
                ) : null}
            </div>
        </>
    );
}
