import { Head, InfiniteScroll, router, usePoll } from '@inertiajs/react';
import type { InfiniteScrollRef } from '@inertiajs/core';
import { Button, Spinner } from '@geocodio/console-ui';
import { useRef, useState, type ReactNode } from 'react';
import { ThreadLogTable } from '@/components/threads/log/ThreadLogTable';
import { filterField, filterSubmenu, sortSubmenu } from '@/components/viewMenu/menuSpec';
import { useListArrangement } from '@/components/viewMenu/useListArrangement';
import { ViewMenu } from '@/components/viewMenu/ViewMenu';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout, TABLE_CARD } from '@/layouts/SettingsLayout';
import { pollInfiniteScroll, refreshLoadedPages } from '@/lib/pollInfiniteScroll';
import { log as threadLog } from '@/routes/threads';
import type { PageProps } from '@/types/shared';
import type { ListArrangement } from '@/types/lists';
import { THREAD_LOG_STATUSES, type ThreadLogCounts, type ThreadLogFacets, type ThreadLogFilters, type ThreadLogPage, type ThreadLogRow, type ThreadLogSort } from '@/types/threadLog';

type Props = PageProps<{
    rows: ThreadLogPage;
    counts: ThreadLogCounts;
    filters: ThreadLogFilters;
    facets: ThreadLogFacets;
    arrangement: ListArrangement | null;
}>;

type FilterPatch = Partial<ThreadLogFilters>;

const CLEARED_FILTERS: FilterPatch = { status: [], sources: [], starters: [], repo: [], pull_request: [], needs_co_owner: false, search: '' };

const PULL_REQUEST_OPTIONS = [
    { key: 'open', label: 'Open' },
    { key: 'merged', label: 'Merged' },
    { key: 'closed', label: 'Closed' },
    { key: 'held', label: 'Held for a co-owner' },
    { key: 'none', label: 'No pull request' },
];

const DAYS: Record<ThreadLogRow['day'], string> = { today: 'Today', this_week: 'This week', older: 'Older' };

const GROUPINGS = [
    { key: 'status', label: 'Status', titleOf: (row: ThreadLogRow) => row.status.label },
    { key: 'day', label: 'Last activity', titleOf: (row: ThreadLogRow) => DAYS[row.day] },
    { key: 'repo', label: 'Repository', titleOf: (row: ThreadLogRow) => row.repo ?? 'No repository' },
    { key: 'source', label: 'Source', titleOf: (row: ThreadLogRow) => row.source.label },
    { key: 'starter', label: 'Started by', titleOf: (row: ThreadLogRow) => row.starter.name },
];

const COLUMNS = [
    { key: 'source', label: 'Source' },
    { key: 'starter', label: 'Started by' },
    { key: 'repo', label: 'Repository' },
    { key: 'pull_request', label: 'Pull request' },
    { key: 'cost', label: 'Cost' },
    { key: 'last_activity', label: 'Last activity' },
];

const SORT_OPTIONS: { label: string; sort: ThreadLogSort; direction: 'asc' | 'desc' }[] = [
    { label: 'Newest activity', sort: 'last_activity', direction: 'desc' },
    { label: 'Oldest activity', sort: 'last_activity', direction: 'asc' },
    { label: 'Source', sort: 'source', direction: 'asc' },
    { label: 'Started by', sort: 'starter', direction: 'asc' },
    { label: 'Repository', sort: 'repo', direction: 'asc' },
];

/** The names of the filters that are on, as the title and the menu show them. The search shows in its own field. */
function filterNames(filters: ThreadLogFilters, facets: ThreadLogFacets): string[] {
    return [
        ...filters.status.map((key) => THREAD_LOG_STATUSES.find((status) => status.key === key)?.label ?? key),
        ...filters.sources.map((key) => facets.sources.find((source) => source.key === key)?.label ?? key),
        ...filters.starters.map((key) => facets.starters.find((starter) => starter.key === key)?.name ?? key),
        ...filters.repo,
        ...filters.pull_request.map((key) => (key === 'open' || key === 'merged' || key === 'closed' ? `${PULL_REQUEST_OPTIONS.find((option) => option.key === key)?.label} PR` : (PULL_REQUEST_OPTIONS.find((option) => option.key === key)?.label ?? key))),
        ...(filters.needs_co_owner ? ['Needs a co-owner'] : []),
    ];
}

function SearchField({ value, onSubmit }: { value: string; onSubmit: (search: string) => void }) {
    const [draft, setDraft] = useState(value);
    const submit = () => draft.trim() !== value && onSubmit(draft.trim());

    return (
        <input
            type="search"
            value={draft}
            onChange={(event) => setDraft(event.target.value)}
            onBlur={submit}
            onKeyDown={(event) => event.key === 'Enter' && submit()}
            placeholder="Search titles"
            aria-label="Search titles"
            data-testid="thread-log-search"
            className="h-8 w-48 rounded-control border border-hair-strong bg-panel px-2.5 text-[12.5px] text-body placeholder:text-muted max-md:h-10 max-md:w-full"
        />
    );
}

function queryFor(filters: ThreadLogFilters) {
    return {
        status: filters.status.length > 0 ? filters.status : undefined,
        sources: filters.sources.length > 0 ? filters.sources : undefined,
        starters: filters.starters.length > 0 ? filters.starters : undefined,
        repo: filters.repo.length > 0 ? filters.repo : undefined,
        pull_request: filters.pull_request.length > 0 ? filters.pull_request : undefined,
        needs_co_owner: filters.needs_co_owner ? 1 : undefined,
        search: filters.search || undefined,
        sort: filters.sort === 'last_activity' && filters.direction === 'desc' ? undefined : filters.sort,
        direction: filters.sort === 'last_activity' && filters.direction === 'desc' ? undefined : filters.direction,
    };
}

export default function Log({ rows, counts, filters, facets, arrangement }: Props) {
    const { isShown, shownColumns, groupKey, levels, groupEntries, columnEntries } = useListArrangement({ list: 'thread-log', saved: arrangement, groupings: GROUPINGS, columns: COLUMNS });
    // Poll only the rows and counts so the infinite scroll keeps the pages already loaded; see pollInfiniteScroll.
    usePoll(15000, () => (levels.length > 0 ? refreshLoadedPages('rows', rows, ['counts', 'facets']) : pollInfiniteScroll(['rows', 'counts', 'facets'])));
    const [loadMoreFailed, setLoadMoreFailed] = useState(false);
    const scrollRef = useRef<InfiniteScrollRef>(null);

    const navigate = (patch: FilterPatch) => {
        router.get(threadLog.url(), queryFor({ ...filters, ...patch }), { preserveState: true, replace: true });
    };

    const onSort = (column: ThreadLogSort) => {
        const isDescendingDefault = column === 'last_activity';
        const direction = filters.sort === column ? (filters.direction === 'asc' ? 'desc' : 'asc') : isDescendingDefault ? 'desc' : 'asc';
        navigate({ sort: column, direction });
    };

    const names = filterNames(filters, facets);
    const isFiltered = names.length > 0 || filters.search !== '';
    const scrollKey = JSON.stringify([queryFor(filters), groupKey]);
    const sections = [
        {
            key: 'arrange',
            entries: [
                filterSubmenu({
                    fields: [
                        filterField({ key: 'status', label: 'Status', options: THREAD_LOG_STATUSES, picked: filters.status, onChange: (status) => navigate({ status }) }),
                        filterField({ key: 'pull-request', label: 'Pull request', options: PULL_REQUEST_OPTIONS, picked: filters.pull_request, onChange: (pull_request) => navigate({ pull_request }) }),
                        filterField({ key: 'repo', label: 'Repository', options: facets.repos.map((repo) => ({ key: repo, label: repo, isMono: true })), picked: filters.repo, onChange: (repo) => navigate({ repo }) }),
                        filterField({ key: 'source', label: 'Source', options: facets.sources, picked: filters.sources, onChange: (sources) => navigate({ sources }) }),
                        filterField({ key: 'starter', label: 'Started by', options: facets.starters.map(({ key, name, count }) => ({ key, label: name, count })), picked: filters.starters, onChange: (starters) => navigate({ starters }) }),
                    ],
                    switches:
                        counts.needsCoOwner > 0 || filters.needs_co_owner
                            ? [{ kind: 'choice', key: 'co-owner', label: 'Needs a co-owner', count: counts.needsCoOwner, isPicked: filters.needs_co_owner, onSelect: () => navigate({ needs_co_owner: !filters.needs_co_owner }), testId: 'filter-co-owner' }]
                            : [],
                    active: names,
                    onClear: () => navigate({ ...CLEARED_FILTERS, search: filters.search }),
                }),
                ...groupEntries,
                sortSubmenu({
                    options: SORT_OPTIONS.map((option) => ({ key: `${option.sort}-${option.direction}`, label: option.label })),
                    picked: `${filters.sort}-${filters.direction}`,
                    onChange: (key) => {
                        const option = SORT_OPTIONS.find(({ sort, direction }) => `${sort}-${direction}` === key);
                        if (option) {
                            navigate({ sort: option.sort, direction: option.direction });
                        }
                    },
                }),
                ...columnEntries,
            ],
        },
    ];

    return (
        <>
            <Head title="Thread log" />
            <SettingsLayout
                slug="thread-log"
                action={
                    <span className="text-[12px] text-muted" data-testid="thread-log-total">
                        {counts.total} {counts.total === 1 ? 'thread' : 'threads'}
                    </span>
                }
            >
                <div className="-ml-2 mb-2 flex flex-wrap items-center gap-2" data-testid="thread-log-toolbar">
                    <ViewMenu title="All threads" sections={sections} filters={names} onClearFilters={() => navigate({ ...CLEARED_FILTERS, search: filters.search })} testId="thread-log-view" className="flex-1" />
                    <SearchField key={filters.search} value={filters.search} onSubmit={(search) => navigate({ search })} />
                </div>

                <div className={TABLE_CARD} data-testid="thread-log-card">
                    {rows.data.length > 0 ? (
                        <InfiniteScroll
                            ref={scrollRef}
                            preserveUrl
                            // A new filter or sort is a fresh visit; the key remounts the scroll so its next-page cursor restarts.
                            key={scrollKey}
                            data="rows"
                            itemsElement="#thread-log-body"
                            params={{
                                onHttpException: () => {
                                    setLoadMoreFailed(true);
                                    return false;
                                },
                                onNetworkError: () => {
                                    setLoadMoreFailed(true);
                                    return false;
                                },
                                onSuccess: () => setLoadMoreFailed(false),
                            }}
                            loading={() => (
                                <div className="flex items-center justify-center gap-2 py-4 text-[12px] text-muted" data-testid="thread-log-loading">
                                    <Spinner size="sm" />
                                    Loading more threads…
                                </div>
                            )}
                        >
                            <ThreadLogTable rows={rows.data} sort={filters.sort} direction={filters.direction} onSort={onSort} levels={levels} isShown={isShown} columns={2 + shownColumns.length} />
                        </InfiniteScroll>
                    ) : isFiltered ? (
                        <div className="flex flex-col items-center gap-3 px-5 py-16 text-center text-[13px] text-muted" data-testid="thread-log-empty-filtered">
                            <p className="text-[15px] text-body">No threads match these filters.</p>
                            <Button variant="secondary" onClick={() => navigate(CLEARED_FILTERS)}>
                                Clear filters
                            </Button>
                        </div>
                    ) : (
                        <div className="px-5 py-16 text-center text-[13px] text-muted" data-testid="thread-log-empty">
                            <p>No threads yet.</p>
                        </div>
                    )}
                </div>
                {loadMoreFailed && (
                    <div className="flex items-center justify-center gap-3 py-4 text-[12px] text-muted" role="alert" data-testid="thread-log-load-failed">
                        Could not load more threads.
                        <Button
                            variant="secondary"
                            data-testid="thread-log-retry"
                            onClick={() => {
                                setLoadMoreFailed(false);
                                scrollRef.current?.fetchNext();
                            }}
                        >
                            Retry
                        </Button>
                    </div>
                )}
            </SettingsLayout>
        </>
    );
}

Log.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
