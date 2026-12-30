import { Head, router } from '@inertiajs/react';
import { Badge, Button, StackedTable, StackedTbody, StackedTd, StackedThead, StackedTr, StatusPill, Th, Tr } from '@geocodio/console-ui';
import { Plus, Star } from 'lucide-react';
import { useMemo, useState, type ReactNode } from 'react';
import { useCommandPaletteActions } from '@/commandPalette/useCommandPaletteActions';
import type { PaletteAction } from '@/commandPalette/types';
import { PublicRepoBadge } from '@/components/repositories/PublicRepoBadge';
import { REPOSITORY_FIELDS, REPOSITORY_SORTS, arrangeRepositories, repositoryOptions, type RepositoryPicks, type RepositorySort } from '@/components/repositories/repositoryList';
import { RepositoryAccessCard } from '@/components/repositoryAccess/RepositoryAccessCard';
import { withHeadings } from '@/components/viewMenu/groupedRows';
import { GroupHeadingRow } from '@/components/viewMenu/GroupHeadingRow';
import { filterField, filterSubmenu, sortSubmenu, type MenuSection } from '@/components/viewMenu/menuSpec';
import { useListArrangement } from '@/components/viewMenu/useListArrangement';
import { ViewMenu } from '@/components/viewMenu/ViewMenu';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout, TABLE_CARD } from '@/layouts/SettingsLayout';
import { clockTime } from '@/lib/format';
import { rowLinkHandlers } from '@/lib/visitRow';
import { useRepositoryAccess } from '@/repositoryAccess/useRepositoryAccess';
import repos from '@/routes/repos';
import type { ListArrangement } from '@/types/lists';
import type { RepositorySummary } from '@/types/repositories';
import type { PageProps } from '@/types/shared';

type Props = PageProps<{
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

const COLUMNS = [
    { key: 'access', label: 'Your access' },
    { key: 'ci', label: 'CI system' },
    { key: 'setup', label: 'Setup' },
    { key: 'base', label: 'Base' },
    { key: 'status', label: 'Status' },
    { key: 'default', label: 'Default' },
    { key: 'tasks_total', label: 'Tasks (total)' },
    { key: 'tasks_7d', label: 'Tasks (7d)' },
    { key: 'review', label: 'Yak checks' },
    { key: 'approval', label: 'Auto-approval' },
];

export default function Index({ repositories, arrangement }: Props) {
    const { access, view } = useRepositoryAccess(repositories.length > 0, ['repositories']);
    const isConnected = access?.state !== 'not_connected';
    const isListShown = isConnected && repositories.length > 0;
    const { isShown, shownColumns, levels, groupEntries, columnEntries } = useListArrangement({ list: 'repositories', saved: arrangement, groupings: REPOSITORY_FIELDS, columns: COLUMNS });
    const [picked, setPicked] = useState<RepositoryPicks>({});
    const [sort, setSort] = useState<RepositorySort>('active');
    const names = REPOSITORY_FIELDS.flatMap(({ key }) => picked[key] ?? []);
    const clearFilters = () => setPicked({});
    const shown = arrangeRepositories(repositories, { picks: picked, levels, sort });
    const sections: MenuSection[] = [
        {
            key: 'arrange',
            entries: [
                filterSubmenu({
                    fields: REPOSITORY_FIELDS.map((field) =>
                        filterField({
                            key: field.key,
                            label: field.label,
                            options: repositoryOptions(repositories, picked, field),
                            picked: picked[field.key] ?? [],
                            onChange: (next) => setPicked({ ...picked, [field.key]: next }),
                        }),
                    ),
                    active: names,
                    onClear: clearFilters,
                }),
                ...groupEntries,
                sortSubmenu({ options: Object.entries(REPOSITORY_SORTS).map(([key, label]) => ({ key, label })), picked: sort, onChange: (key) => setSort(key as RepositorySort) }),
                ...columnEntries,
            ],
        },
    ];

    const actions = useMemo<PaletteAction[]>(() => (isConnected ? [{ id: 'repositories-add', label: 'Add repository', keywords: ['new', 'create', 'connect', 'github'], href: repos.create.url() }] : []), [isConnected]);
    useCommandPaletteActions('Repositories', actions);

    return (
        <>
            <Head title="Repositories" />
            <SettingsLayout
                slug="repositories"
                action={
                    isListShown ? (
                        <Button variant="primary" icon={<Plus size={13} />} onClick={() => router.visit(repos.create.url())}>
                            Add repository
                        </Button>
                    ) : undefined
                }
            >
                {isListShown && (
                    <div className="-mx-2 mb-2">
                        <ViewMenu title="All repositories" sections={sections} filters={names} onClearFilters={clearFilters} testId="repositories-view" />
                    </div>
                )}

                    {isListShown && access?.state === 'late' && access.readAt !== null && (
                        <p className="mb-3 rounded-control bg-warn-soft px-3.5 py-2.5 text-[13px]" role="status" data-testid="access-late">
                            GitHub does not answer. This list shows the access that Yak read at {clockTime(new Date(access.readAt))}. Yak keeps trying.
                        </p>
                    )}
                    {isListShown && shown.length === 0 ? (
                        <div className="flex flex-col items-center gap-3 px-4 py-16 text-center text-[13px] text-muted" data-testid="repositories-empty-filtered">
                            <p className="text-body">No repositories match these filters.</p>
                            <Button variant="secondary" onClick={clearFilters}>Clear filters</Button>
                        </div>
                    ) : isListShown ? (
                        // The rows are no links, so the keyboard needs the card itself to scroll a table that is wider than it.
                    <div className={TABLE_CARD} tabIndex={0} role="region" aria-label="Table of repositories">
                            <StackedTable className="w-full">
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
                                                    {repo.needsDatasetApproval && <Badge tone="warn">Dataset needs approval</Badge>}
                                                </span>
                                                {repo.name !== repo.slug && <span className="block text-[11px] text-muted">{repo.name}</span>}
                                            </StackedTd>
                                            {isShown('access') && (
                                                <StackedTd label="Your access">
                                                    {repo.access === 'read' ? (
                                                        <span title="You can read it on GitHub. A risky change that you ask for waits for somebody who can write to it.">Read</span>
                                                    ) : (
                                                        <span className="text-muted">{repo.access === 'admin' ? 'Admin' : 'Write'}</span>
                                                    )}
                                                </StackedTd>
                                            )}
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
                                                <StackedTd label="Yak checks">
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
                        </div>
                    ) : (
                        view !== null && <div className="py-6"><RepositoryAccessCard view={view} /></div>
                    )}
            </SettingsLayout>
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
