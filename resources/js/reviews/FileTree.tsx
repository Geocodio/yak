import { Button, Checkbox, Menu, Skeleton, cn } from '@geocodio/console-ui';
import { Check, ChevronDown, ChevronRight, File, Folder } from 'lucide-react';
import { useMemo, useState, type ReactNode, type Ref } from 'react';
import { Fold } from '@/components/Fold';
import { useLinearAnswer } from '@/components/threads/linear/useLinearAnswer';
import { useContentEntrance } from '@/lib/useContentEntrance';
import { FilterInput } from '@/threads/panels/changes/FilterInput';
import { StatusTile } from '@/threads/panels/changes/StatusTile';
import { tree as treeRoute } from '@/routes/reviews';
import type { ReviewFile } from '@/types/review-page';
import { folderTree, type FileSection, type TreeNode } from './fileGroups';
import { asDiffFile } from './reviewFiles';
import { useReview } from './ReviewContext';

export type GroupBy = 'purpose' | 'folder';

const ROW = 'flex h-[26px] w-full cursor-pointer items-center gap-1.5 rounded-control pr-2 text-left font-mono text-[12.5px] outline-offset-[-2px] hover:bg-panel-2 max-lg:h-11 max-lg:text-[14px]';

function Tree<Item>({ nodes, depth = 0, isOpenAtFirst, renderFile, className }: { className?: string; nodes: TreeNode<Item>[]; depth?: number; isOpenAtFirst: boolean; renderFile: (file: Item, name: string, padding: number) => ReactNode }) {
    const [toggled, setToggled] = useState<Set<string>>(new Set());

    return (
        <ul className={cn('m-0 list-none p-0', className)}>
            {nodes.map((node) => {
                const padding = 4 + depth * 14;

                if (node.kind === 'file') {
                    return <li key={node.path}>{renderFile(node.file, node.name, padding)}</li>;
                }

                const isOpen = toggled.has(node.path) !== isOpenAtFirst;
                const toggle = () => setToggled((current) => {
                    const next = new Set(current);
                    if (!next.delete(node.path)) {
                        next.add(node.path);
                    }

                    return next;
                });

                return (
                    <li key={node.path}>
                        <button type="button" className={cn(ROW, 'text-muted')} style={{ paddingLeft: padding }} aria-expanded={isOpen} onClick={toggle}>
                            <ChevronRight size={12} aria-hidden className={cn('shrink-0', 'transition-[rotate] duration-150 motion-reduce:transition-none', isOpen && 'rotate-90')} />
                            <Folder size={14} aria-hidden className="shrink-0" />
                            <span className="truncate" title={node.path}>{node.name}</span>
                        </button>
                        <Fold isOpen={isOpen}>
                            <Tree nodes={node.children} depth={depth + 1} isOpenAtFirst={isOpenAtFirst} renderFile={renderFile} />
                        </Fold>
                    </li>
                );
            })}
        </ul>
    );
}

/** More files than this do not fit in a list that a person reads. */
const MAX_FOUND = 200;

function AllFiles({ filter, changed, current, onPick }: { filter: string; changed: Set<string>; current: string | null; onPick: (path: string) => void }) {
    const { address, headSha } = useReview();
    const { answer, retry } = useLinearAnswer<{ paths: string[] | null }>(treeRoute.url(address, { query: { head: headSha } }));
    const paths = answer?.data?.paths ?? null;
    const found = useMemo(() => (paths ?? []).filter((path) => path.toLowerCase().includes(filter)), [paths, filter]);
    const nodes = useMemo(() => folderTree((filter === '' ? found : found.slice(0, MAX_FOUND)).map((path) => ({ path }))), [found, filter]);

    const entrance = useContentEntrance(paths === null);

    if (paths === null) {
        return answer?.state === 'unreachable' || answer?.state === 'ready' ? (
            <div className={cn('flex flex-col items-start gap-2 text-[12.5px] text-muted', entrance)}>
                {answer.state === 'ready' ? 'This repository has too many files to list here.' : 'GitHub did not give the list of files.'}
                {answer.state === 'unreachable' && <Button onClick={retry}>Try again</Button>}
            </div>
        ) : (
            <div role="status" aria-label="Loading all files" className="flex flex-col gap-2.5">{['w-2/3', 'w-1/2', 'w-3/4', 'w-2/5'].map((width) => <Skeleton key={width} className={cn('h-3.5', width)} />)}</div>
        );
    }

    return (
        <>
            <Tree
                // The folders open for a search and close again after it.
                key={filter === '' ? 'all' : 'found'}
                className={entrance}
                nodes={nodes}
                isOpenAtFirst={filter !== ''}
                renderFile={({ path }, name, padding) => (
                    <button type="button" className={cn(ROW, path === current && 'bg-panel-2 font-medium')} style={{ paddingLeft: padding + 16 }} aria-current={path === current || undefined} onClick={() => onPick(path)}>
                        <File size={13} aria-hidden className="shrink-0 text-muted" />
                        <span className="min-w-0 flex-1 truncate" title={path}>{name}</span>
                        {changed.has(path) && <span className="text-[11px] text-accent-text">changed</span>}
                    </button>
                )}
            />
            {found.length === 0 && <p className="text-[12.5px] text-muted">No file with that name.</p>}
            {filter !== '' && found.length > MAX_FOUND && <p className="text-[12px] text-muted">The first {MAX_FOUND} of {found.length} files. Type more to find yours.</p>}
        </>
    );
}

type Props = {
    sections: FileSection<ReviewFile>[];
    /** Files with a finding of Yak that is still open. */
    marked: Set<string>;
    current: string | null;
    onPick: (path: string) => void;
    onPickAny: (path: string) => void;
    groupBy: GroupBy;
    onGroupBy: (groupBy: GroupBy) => void;
    filterRef: Ref<HTMLInputElement>;
};

/** The files of the change in groups, or every file of the repository. */
export function FileTree({ sections, marked, current, onPick, onPickAny, groupBy, onGroupBy, filterRef }: Props) {
    const { draft } = useReview();
    const [scope, setScope] = useState<'changed' | 'all'>('changed');
    const [filter, setFilter] = useState('');
    const wanted = filter.trim().toLowerCase();
    const files = useMemo(() => sections.flatMap((section) => section.files), [sections]);
    const changed = useMemo(() => new Set(files.map(({ path }) => path)), [files]);
    const isViewed = (path: string) => draft.viewed[path] === 'viewed';
    const shown = sections.map((section) => {
        const found = wanted === '' ? section.files : section.files.filter(({ path }) => path.toLowerCase().includes(wanted));

        return { ...section, files: found, nodes: wanted === '' ? section.nodes : folderTree(found) };
    }).filter((section) => section.files.length > 0);

    return (
        <div className="flex min-h-0 flex-1 flex-col" data-testid="review-tree">
            <div className="flex shrink-0 flex-col gap-2.5 px-2.5 pt-2.5 pb-2 in-[[role=dialog]]:px-0">
                <div role="group" aria-label="Which files" className="grid grid-cols-2 gap-0.5 rounded-control bg-panel-2 p-0.5">
                    {([['changed', `Changed ${files.length}`], ['all', 'Everything']] as const).map(([key, label]) => (
                        <button key={key} type="button" aria-pressed={scope === key} onClick={() => setScope(key)} className={cn('h-7 cursor-pointer rounded-[6px] text-[12.5px] max-lg:h-10', scope === key ? 'bg-panel font-semibold shadow-sm' : 'text-muted hover:text-body')}>
                            {label}
                        </button>
                    ))}
                </div>
                <div className="flex [&_input]:w-full [&_input]:max-w-none"><FilterInput ref={filterRef} value={filter} onChange={setFilter} /></div>
                {scope === 'changed' && (
                    <div className="flex items-center gap-1.5 text-[12px] text-muted">
                        Group by
                        <Menu
                            trigger={<span className="inline-flex items-center gap-1 font-semibold text-body">{groupBy === 'purpose' ? 'What they do' : 'Folder'}<ChevronDown size={12} aria-hidden /></span>}
                            className="cursor-pointer rounded-control px-1 py-0.5 hover:bg-panel-2"
                            align="start"
                            items={[
                                { key: 'purpose', label: 'What they do', checked: groupBy === 'purpose', onSelect: () => onGroupBy('purpose') },
                                { key: 'folder', label: 'Folder', checked: groupBy === 'folder', onSelect: () => onGroupBy('folder') },
                            ]}
                        />
                    </div>
                )}
            </div>
            {/* `relative` keeps the hidden inputs of the checkboxes inside: without it they make the whole page scroll. */}
            <div className="relative min-h-0 flex-1 overflow-y-auto overscroll-contain px-2.5 pb-6 in-[[role=dialog]]:px-0">
                {scope === 'all' && <AllFiles filter={wanted} changed={changed} current={current} onPick={(path) => (changed.has(path) ? onPick(path) : onPickAny(path))} />}
                {scope === 'changed' && shown.length === 0 && <p className="text-[12.5px] text-muted">{files.length === 0 ? 'No files here.' : 'No changed file with that name.'}</p>}
                {scope === 'changed' && shown.map((section) => {
                    const viewed = section.files.filter(({ path }) => isViewed(path)).length;

                    return (
                        <section key={section.key} className="mb-3" aria-label={section.label ?? 'All files'}>
                            <div className="flex h-8 items-center justify-between">
                                <h3 className="m-0 text-[12.5px] font-semibold">{section.label ?? 'All files'}</h3>
                                <span className="flex items-center gap-1.5 pr-2 text-[12px] text-muted">
                                    <Checkbox checked={viewed === section.files.length ? true : viewed === 0 ? false : 'indeterminate'} onCheckedChange={() => draft.setViewed(section.files.map(({ path }) => path), viewed < section.files.length)} label={`${section.label ?? 'All files'}: mark as viewed`} hideLabel />
                                    <span className="tnum">{viewed}/{section.files.length}</span>
                                </span>
                            </div>
                            <Tree
                                nodes={section.nodes}
                                isOpenAtFirst
                                renderFile={(file, name, padding) => (
                                    <button type="button" className={cn(ROW, file.path === current && 'bg-panel-2', isViewed(file.path) && 'text-muted')} style={{ paddingLeft: padding + 16 }} aria-current={file.path === current || undefined} onClick={() => onPick(file.path)} data-testid="review-tree-file" title={file.path}>
                                        <StatusTile status={asDiffFile(file).status} />
                                        <span className="min-w-0 flex-1 truncate">{name}</span>
                                        {marked.has(file.path) && <span role="img" aria-label="Yak found something" className="size-2 shrink-0 rounded-pill bg-warn" />}
                                        {isViewed(file.path) ? (
                                            <Check size={13} role="img" aria-label="Viewed" className="shrink-0" />
                                        ) : (
                                            <span className="tnum shrink-0 text-[11.5px]">
                                                {file.additions > 0 && <span className="text-ok">+{file.additions}</span>} {file.deletions > 0 && <span className="text-fail">-{file.deletions}</span>}
                                            </span>
                                        )}
                                    </button>
                                )}
                            />
                        </section>
                    );
                })}
            </div>
        </div>
    );
}
