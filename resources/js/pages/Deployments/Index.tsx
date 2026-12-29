import { Head, InfiniteScroll, Link, router, usePoll } from '@inertiajs/react';
import { Badge, Button, cn, Spinner, StackedTable, StackedTbody, StackedTd, StackedThead, StackedTr, StatusPill, Th, Tooltip, Tr } from '@geocodio/console-ui';
import type { ReactNode } from 'react';
import { withHeadings } from '@/components/viewMenu/groupedRows';
import { GroupHeadingRow } from '@/components/viewMenu/GroupHeadingRow';
import { filterField, filterSubmenu, sortSubmenu, type MenuSection } from '@/components/viewMenu/menuSpec';
import { useListArrangement } from '@/components/viewMenu/useListArrangement';
import { ViewMenu } from '@/components/viewMenu/ViewMenu';
import { useEmbed } from '@/embed/useEmbed';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout, TABLE_CARD } from '@/layouts/SettingsLayout';
import { useRowEntrance } from '@/lib/useRowEntrance';
import { pollInfiniteScroll, refreshLoadedPages } from '@/lib/pollInfiniteScroll';
import { deployments as deploymentsIndex } from '@/routes';
import embedDeployments from '@/routes/app/embed/deployments';
import { show } from '@/routes/deployments';
import type { DeploymentFilters, DeploymentRow } from '@/types/deployments';
import type { ListArrangement } from '@/types/lists';
import type { PageProps } from '@/types/shared';

type Props = PageProps<{
    deployments: {
        data: DeploymentRow[];
        current_page: number;
        last_page: number;
        per_page: number;
    };
    filters: DeploymentFilters;
    arrangement: ListArrangement | null;
}>;

const GROUPINGS = [
    { key: 'repo', label: 'Repository', titleOf: (row: DeploymentRow) => row.repoSlug, isMono: true },
    { key: 'status', label: 'Status', titleOf: (row: DeploymentRow) => row.statusLabel },
];

const COLUMNS = [
    { key: 'repo', label: 'Repository' },
    { key: 'status', label: 'Status' },
    { key: 'last_accessed', label: 'Last accessed' },
    { key: 'url', label: 'Preview URL' },
];

const SORTS = [
    { key: 'last_accessed', label: 'Last accessed' },
    { key: 'branch', label: 'Branch name' },
];

export default function Index({ deployments, filters, arrangement }: Props) {
    const entranceClass = useRowEntrance(deployments.data.map((row) => row.id));

    const isEmbed = useEmbed() !== null;
    const { isShown, shownColumns, groupKey, levels, groupEntries, columnEntries } = useListArrangement({ list: 'deployments', saved: arrangement, groupings: GROUPINGS, columns: COLUMNS });
    // Only `deployments` needs a poll -- see the matching comment in
    // Tasks/Index.tsx for why `only` (a partial reload) is required to keep
    // the scroll prop's merge-by-id behavior active instead of replacing the
    // whole list and losing any pages the user scrolled into.
    usePoll(15000, () => (levels.length > 0 ? refreshLoadedPages('deployments', deployments) : pollInfiniteScroll(['deployments'])));

    const navigate = (patch: Partial<Omit<DeploymentFilters, 'options'>>) => {
        const { scope, status, repo, sort } = { ...filters, ...patch };

        router.get(
            isEmbed ? embedDeployments.index.url() : deploymentsIndex.url(),
            { status: [...(scope === 'all' ? ['all'] : []), ...status], repo, sort: sort === 'branch' ? sort : undefined },
            { preserveState: true, replace: true },
        );
    };
    const statuses = filters.options.statuses.map(({ value, label }) => ({ key: value, label }));
    const names = [...filters.status.map((value) => statuses.find((status) => status.key === value)?.label ?? value), ...filters.repo];
    const clearFilters = () => navigate({ status: [], repo: [] });
    const scope = (key: DeploymentFilters['scope'], label: string) => ({ kind: 'choice' as const, key, label, isPicked: filters.scope === key, onSelect: () => navigate({ scope: key }), closes: true, testId: `deployments-scope-${key}` });
    const sections: MenuSection[] = [
        { key: 'views', picks: 'one', entries: [scope('active', 'Active deployments'), scope('all', 'All deployments')] },
        {
            key: 'arrange',
            entries: [
                filterSubmenu({
                    fields: [
                        filterField({ key: 'status', label: 'Status', options: statuses, picked: filters.status, onChange: (status) => navigate({ status }) }),
                        filterField({ key: 'repo', label: 'Repository', options: filters.options.repos.map((repo) => ({ key: repo, label: repo, isMono: true })), picked: filters.repo, onChange: (repo) => navigate({ repo }) }),
                    ],
                    active: names,
                    onClear: clearFilters,
                }),
                ...groupEntries,
                sortSubmenu({ options: SORTS, picked: filters.sort, onChange: (sort) => navigate({ sort: sort as DeploymentFilters['sort'] }) }),
                ...columnEntries,
            ],
        },
    ];

    return (
        <>
            <Head title="Deployments" />
            <SettingsLayout slug="deployments">
                <div className="-mx-2 mb-2" data-testid={isEmbed ? 'embed-toolbar' : 'deployments-toolbar'}>
                    <ViewMenu title={filters.scope === 'all' ? 'All deployments' : 'Active deployments'} sections={sections} filters={names} onClearFilters={clearFilters} testId="deployments-view" />
                </div>

                    {deployments.data.length > 0 ? (
                        <InfiniteScroll
                            preserveUrl
                            key={JSON.stringify([filters.scope, filters.status, filters.repo, filters.sort, groupKey])}
                            data="deployments"
                            itemsElement="#deployments-table-body"
                            loading={() => (
                                <div className="flex items-center justify-center gap-2 py-4 text-[12px] text-muted">
                                    <Spinner size="sm" />
                                    Loading more deployments…
                                </div>
                            )}
                        >
                            <div className={TABLE_CARD}>
                                <StackedTable className="w-full">
                                    <StackedThead>
                                        <Tr>
                                            <Th>Branch</Th>
                                            {shownColumns.map(({ key, label }) => (
                                                <Th key={key}>{label}</Th>
                                            ))}
                                        </Tr>
                                    </StackedThead>
                                    <StackedTbody id="deployments-table-body">
                                        {withHeadings(deployments.data, levels).map((entry) => {
                                            if (entry.kind === 'heading') {
                                                return <GroupHeadingRow key={entry.key} heading={entry} columns={1 + shownColumns.length} />;
                                            }
                                            const deployment = entry.row;

                                            return (
                                            <StackedTr key={deployment.id} data-testid={`deployment-row-${deployment.id}`} className={cn(deployment.longLived && 'bg-accent-soft/40', entranceClass(deployment.id))}>
                                                <StackedTd label="Branch">
                                                    <div className="flex items-center max-md:flex-wrap">
                                                        <Link href={isEmbed ? embedDeployments.show.url(deployment.id) : show.url(deployment.id)} className="font-medium text-accent-text hover:underline">
                                                            {deployment.branch}
                                                        </Link>
                                                        {deployment.longLived && (
                                                            <Tooltip label={`Hibernates after ${deployment.hibernatesAfter}`}>
                                                                <Badge tone="info" className="ml-2">
                                                                    Long-lived
                                                                    <span className="md:hidden"> · Hibernates after {deployment.hibernatesAfter}</span>
                                                                </Badge>
                                                            </Tooltip>
                                                        )}
                                                    </div>
                                                </StackedTd>
                                                {isShown('repo') && (
                                                    <StackedTd label="Repository" className="text-muted">
                                                        {deployment.repoSlug}
                                                    </StackedTd>
                                                )}
                                                {isShown('status') && (
                                                    <StackedTd label="Status">
                                                        <StatusPill tone={deployment.tone} label={deployment.statusLabel} />
                                                    </StackedTd>
                                                )}
                                                {isShown('last_accessed') && (
                                                    <StackedTd label="Last accessed" className="text-muted">
                                                        {deployment.lastAccessedAgo ?? '—'}
                                                    </StackedTd>
                                                )}
                                                {isShown('url') && (
                                                    <StackedTd label="Preview URL" className="max-md:break-all">
                                                        <a href={`https://${deployment.hostname}`} target="_blank" rel="noopener" className={cn('text-accent-text hover:underline')}>
                                                            {deployment.hostname}
                                                        </a>
                                                    </StackedTd>
                                                )}
                                            </StackedTr>
                                            );
                                        })}
                                    </StackedTbody>
                                </StackedTable>
                            </div>
                        </InfiniteScroll>
                    ) : (
                        <div className="flex flex-col items-center gap-3 px-4 py-16 text-center text-[13px] text-muted sm:px-5">
                            {names.length > 0 ? (
                                <>
                                    <p className="text-body">No deployments match these filters.</p>
                                    <Button variant="secondary" onClick={clearFilters}>Clear filters</Button>
                                </>
                            ) : (
                                <p>No deployments found.</p>
                            )}
                        </div>
                    )}
            </SettingsLayout>
        </>
    );
}

Index.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
