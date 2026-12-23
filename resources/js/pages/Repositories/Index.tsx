import { Head, router } from '@inertiajs/react';
import { Badge, Button, PageHeader, StackedTable, StackedTbody, StackedTd, StackedThead, StackedTr, StatusPill, Th, Tr } from '@geocodio/console-ui';
import { Plus, Star } from 'lucide-react';
import { useMemo, useState, type ReactNode } from 'react';
import { useCommandPaletteActions } from '@/commandPalette/useCommandPaletteActions';
import type { PaletteAction } from '@/commandPalette/types';
import { PublicRepoBadge } from '@/components/repositories/PublicRepoBadge';
import { withHeadings } from '@/components/viewMenu/groupedRows';
import { GroupHeadingRow } from '@/components/viewMenu/GroupHeadingRow';
import { filterField, filterSubmenu, sortSubmenu, type MenuSection } from '@/components/viewMenu/menuSpec';
import { useListArrangement } from '@/components/viewMenu/useListArrangement';
import { ViewMenu } from '@/components/viewMenu/ViewMenu';
import { AppLayout } from '@/layouts/AppLayout';
import { rowLinkHandlers } from '@/lib/visitRow';
import repos from '@/routes/repos';
import type { ListArrangement } from '@/types/lists';
import type { RepositorySummary } from '@/types/repositories';
import type { PageProps } from '@/types/shared';

type Props = PageProps<{
    canAdd: boolean;
    repositories: RepositorySummary[];
    arrangement: ListArrangement | null;
}>;

const SETUP_TONE: Record<string, 'ok' | 'warn' | 'fail' | 'info' | 'idle'> = {
    ready: 'ok',
    running: 'info',
    pending: 'idle',
    failed: 'fail',
};

function setupTone(status: string): 'ok' | 'warn' | 'fail' | 'info' | 'idle' {
    return SETUP_TONE[status] ?? 'idle';
}

/** What a repository can be grouped by and filtered on: the page has every row, so it does both by itself. */
const FIELDS = [
    { key: 'status', label: 'Status', titleOf: (repo: RepositorySummary) => (repo.isActive ? 'Active' : 'Inactive') },
    { key: 'setup', label: 'Setup', titleOf: (repo: RepositorySummary) => ucfirst(repo.setupStatus) },
    { key: 'review', label: 'PR review', titleOf: (repo: RepositorySummary) => (repo.prReviewEnabled ? 'Review on' : 'Review off') },
    { key: 'ci', label: 'CI system', titleOf: (repo: RepositorySummary) => repo.ciLabel },
];

const COLUMNS = [
    { key: 'ci', label: 'CI system' },
    { key: 'setup', label: 'Setup' },
    { key: 'base', label: 'Base' },
    { key: 'status', label: 'Status' },
    { key: 'default', label: 'Default' },
    { key: 'tasks_total', label: 'Tasks (total)' },
    { key: 'tasks_7d', label: 'Tasks (7d)' },
    { key: 'review', label: 'PR review' },
    { key: 'approval', label: 'Auto-approval' },
];

/** The server sends the active repositories first, then the default one, then by name. */
const SORTS = { active: 'Active first', name: 'A to Z', tasks_7d: 'Most tasks this week', tasks_total: 'Most tasks' };
type Sort = keyof typeof SORTS;

const COMPARE: Record<Sort, (a: RepositorySummary, b: RepositorySummary) => number> = {
    active: () => 0,
    name: (a, b) => a.slug.localeCompare(b.slug),
    tasks_7d: (a, b) => b.tasks7d - a.tasks7d,
    tasks_total: (a, b) => b.tasksTotal - a.tasksTotal,
};

export default function Index({ canAdd, repositories, arrangement }: Props) {
    const { isShown, shownColumns, levels, groupEntries, columnEntries } = useListArrangement({ list: 'repositories', saved: arrangement, groupings: FIELDS, columns: COLUMNS });
    const [picked, setPicked] = useState<Record<string, string[]>>({});
    const [sort, setSort] = useState<Sort>('active');
    const names = FIELDS.flatMap(({ key }) => picked[key] ?? []);
    const clearFilters = () => setPicked({});
    const matches = (repo: RepositorySummary, except?: string) => FIELDS.every(({ key, titleOf }) => key === except || (picked[key] ?? []).length === 0 || picked[key].includes(titleOf(repo)));
    const shown = repositories
        .filter((repo) => matches(repo))
        .sort((a, b) => levels.reduce((order, { titleOf }) => order || titleOf(a).localeCompare(titleOf(b)), 0) || COMPARE[sort](a, b));
    const sections: MenuSection[] = [
        {
            key: 'arrange',
            entries: [
                filterSubmenu({
                    fields: FIELDS.map(({ key, label, titleOf }) =>
                        filterField({
                            key,
                            label,
                            options: [...new Set(repositories.map(titleOf))].sort().map((title) => ({ key: title, label: title, count: repositories.filter((repo) => titleOf(repo) === title && matches(repo, key)).length })),
                            picked: picked[key] ?? [],
                            onChange: (next) => setPicked({ ...picked, [key]: next }),
                        }),
                    ),
                    active: names,
                    onClear: clearFilters,
                }),
                ...groupEntries,
                sortSubmenu({ options: (Object.keys(SORTS) as Sort[]).map((key) => ({ key, label: SORTS[key] })), picked: sort, onChange: (key) => setSort(key as Sort) }),
                ...columnEntries,
            ],
        },
    ];

    const actions = useMemo<PaletteAction[]>(() => (canAdd ? [{ id: 'repositories-add', label: 'Add repository', keywords: ['new', 'create', 'connect', 'github'], href: repos.create.url() }] : []), [canAdd]);
    useCommandPaletteActions('Repositories', actions);

    return (
        <>
            <Head title="Repositories" />
            <PageHeader
                crumbs={['Repositories']}
                actions={
                    canAdd ? (
                        <Button variant="primary" icon={<Plus size={13} />} onClick={() => router.visit(repos.create.url())}>
                            Add repository
                        </Button>
                    ) : undefined
                }
            />

            {repositories.length > 0 && (
                <div className="px-2 py-2 sm:px-3">
                    <ViewMenu title="All repositories" sections={sections} filters={names} onClearFilters={clearFilters} testId="repositories-view" />
                </div>
            )}

            <div className="min-h-0 flex-1 overflow-auto">
                {repositories.length > 0 && shown.length === 0 ? (
                    <div className="flex flex-col items-center gap-3 px-4 py-16 text-center text-[13px] text-muted" data-testid="repositories-empty-filtered">
                        <p className="text-body">No repositories match these filters.</p>
                        <Button variant="secondary" onClick={clearFilters}>Clear filters</Button>
                    </div>
                ) : repositories.length > 0 ? (
                    <StackedTable className="w-full max-md:px-4">
                        <StackedThead>
                            <Tr>
                                <Th>Slug</Th>
                                {shownColumns.map(({ key, label }) => (
                                    <Th key={key} className={key.startsWith('tasks') ? 'text-right' : undefined}>{label}</Th>
                                ))}
                            </Tr>
                        </StackedThead>
                        <StackedTbody>
                            {withHeadings(shown, levels, { isWhole: true }).map((entry) => {
                                if (entry.kind === 'heading') {
                                    return <GroupHeadingRow key={entry.key} heading={entry} columns={1 + shownColumns.length} />;
                                }
                                const repo = entry.row;

                                return (
                                <StackedTr
                                    key={repo.slug}
                                    interactive
                                    data-testid={`repo-row-${repo.slug}`}
                                    {...rowLinkHandlers(repos.edit.url(repo.slug))}
                                    className={repo.isActive ? undefined : 'opacity-60'}
                                >
                                    <StackedTd label="Slug">
                                        <span className="inline-flex flex-wrap items-center gap-x-2 gap-y-1 md:flex-nowrap md:whitespace-nowrap">
                                            <span className="font-medium text-accent">{repo.slug}</span>
                                            {repo.isPublic && !repo.isVisibilityUnknown && <PublicRepoBadge />}
                                        </span>
                                        {repo.name !== repo.slug && <span className="block text-[11px] text-muted">{repo.name}</span>}
                                    </StackedTd>
                                    {isShown('ci') && (
                                        <StackedTd label="CI system" className="text-muted">
                                            {repo.ciLabel}
                                        </StackedTd>
                                    )}
                                    {isShown('setup') && (
                                        <StackedTd label="Setup">
                                            <StatusPill tone={setupTone(repo.setupStatus)} label={ucfirst(repo.setupStatus)} pulse={repo.setupStatus === 'running'} />
                                        </StackedTd>
                                    )}
                                    {isShown('base') && (
                                        <StackedTd label="Base">
                                            {repo.sandboxBaseVersion === null ? (
                                                <span className="text-faint" title="No sandbox template provisioned yet">
                                                    &mdash;
                                                </span>
                                            ) : repo.sandboxBaseVersion === repo.currentBaseVersion ? (
                                                <Badge tone="ok" className="tnum">
                                                    v{repo.sandboxBaseVersion}
                                                </Badge>
                                            ) : (
                                                <Badge tone="warn" className="tnum" title={`Template drift -- current yak-base is v${repo.currentBaseVersion}. Next task run will re-provision.`}>
                                                    v{repo.sandboxBaseVersion} &rarr; v{repo.currentBaseVersion}
                                                </Badge>
                                            )}
                                        </StackedTd>
                                    )}
                                    {isShown('status') && (
                                        <StackedTd label="Status">
                                            <StatusPill tone={repo.isActive ? 'ok' : 'idle'} label={repo.isActive ? 'Active' : 'Inactive'} />
                                        </StackedTd>
                                    )}
                                    {isShown('default') && (
                                        <StackedTd label="Default">
                                            {repo.isDefault ? <Star size={14} className="fill-accent text-accent" /> : <span className="text-faint">&mdash;</span>}
                                        </StackedTd>
                                    )}
                                    {isShown('tasks_total') && (
                                        <StackedTd label="Tasks (total)" className={cnCount(repo.tasksTotal)}>
                                            {repo.tasksTotal}
                                        </StackedTd>
                                    )}
                                    {isShown('tasks_7d') && (
                                        <StackedTd label="Tasks (7d)" className={cnCount(repo.tasks7d)}>
                                            {repo.tasks7d}
                                        </StackedTd>
                                    )}
                                    {isShown('review') && (
                                        <StackedTd label="PR review">
                                            {repo.prReviewEnabled ? (
                                                <div className="flex flex-col gap-0.5">
                                                    <Badge tone="ok" className="w-fit">
                                                        On
                                                    </Badge>
                                                    {repo.prReviews30d > 0 && <span className="text-[11px] text-muted">{repo.prReviews30d} in 30d</span>}
                                                </div>
                                            ) : (
                                                <span className="text-faint">&mdash;</span>
                                            )}
                                        </StackedTd>
                                    )}
                                    {isShown('approval') && (
                                        <StackedTd label="Auto-approval">
                                            {repo.approvalLevel === 1 ? (
                                                <span className="text-muted">Off</span>
                                            ) : (
                                                <Badge tone={repo.approvalMode === 'enforce' ? 'warn' : 'neutral'} className="tnum">
                                                    DEFCON {repo.approvalLevel} · {repo.approvalMode === 'enforce' ? 'armed' : 'shadow'}
                                                </Badge>
                                            )}
                                        </StackedTd>
                                    )}
                                </StackedTr>
                                );
                            })}
                        </StackedTbody>
                    </StackedTable>
                ) : (
                    <div className="flex flex-col items-center gap-3 px-4 py-16 text-center text-[13px] text-muted sm:px-5">
                        <p>{canAdd ? 'No repositories yet. Add one so Yak can clone and work on it.' : 'No repositories yet. An admin can add one so Yak can clone and work on it.'}</p>
                    </div>
                )}
            </div>
        </>
    );
}

function cnCount(value: number): string {
    return ['tnum md:text-right', value === 0 ? 'text-faint' : 'text-muted'].join(' ');
}

function ucfirst(value: string): string {
    return value.charAt(0).toUpperCase() + value.slice(1);
}

Index.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
