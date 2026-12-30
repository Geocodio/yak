import { Head, InfiniteScroll, router, usePoll } from '@inertiajs/react';
import { Button, PageHeader, Spinner, TextInput } from '@geocodio/console-ui';
import { Eye, FunnelX } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { ObservationEntry } from '@/components/observations/ObservationEntry';
import { ObservationViews } from '@/components/observations/ObservationViews';
import { timelineOf } from '@/components/observations/timeline';
import { WeekSummary } from '@/components/observations/WeekSummary';
import { filterField, type MenuSection } from '@/components/viewMenu/menuSpec';
import { ViewMenu } from '@/components/viewMenu/ViewMenu';
import { AppLayout } from '@/layouts/AppLayout';
import { formatDayLabel } from '@/lib/format';
import { pollInfiniteScroll } from '@/lib/pollInfiniteScroll';
import { useRowEntrance } from '@/lib/useRowEntrance';
import { observations as observationsIndex } from '@/routes';
import type { ObservationFilters, ObservationFilterValues, ObservationPage, ObservationWeek } from '@/types/observations';
import type { PageProps } from '@/types/shared';

type Props = PageProps<{ observations: ObservationPage; week: ObservationWeek; filters: ObservationFilters }>;

const OUTCOMES = [
    { key: 'acted', label: 'Opened a thread' },
    { key: 'declined', label: 'Took no action' },
];

const SEARCH_DELAY = 300;

export default function Index({ observations, week, filters }: Props) {
    // A partial reload keeps the scroll prop's merge by id; a full one would drop the pages scrolled into.
    usePoll(30000, pollInfiniteScroll(['observations', 'week']));

    const { options, ...values } = filters;
    const [search, setSearch] = useState(filters.search);
    const [openRowId, setOpenRowId] = useState<number | null>(null);
    const searchTimer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
    const entranceClass = useRowEntrance(observations.data.map((row) => row.id));
    const days = timelineOf(observations.data);
    const isFiltered = Object.values(values).some((value) => value !== '');

    useEffect(() => () => clearTimeout(searchTimer.current), []);

    const filter = (next: Partial<ObservationFilterValues>) => {
        clearTimeout(searchTimer.current);
        const picked = Object.entries({ ...values, search, ...next }).filter(([, value]) => value !== '');
        router.get(observationsIndex.url(), Object.fromEntries(picked), { preserveState: true, preserveScroll: true, replace: true });
    };
    const searchFor = (text: string) => {
        setSearch(text);
        clearTimeout(searchTimer.current);
        searchTimer.current = setTimeout(() => filter({ search: text }), SEARCH_DELAY);
    };
    const clear = () => {
        setSearch('');
        filter({ repo: '', outcome: '', source: '', reason: '', thread: '', until: '', search: '' });
    };

    const single = (value: string) => (value === '' ? [] : [value]);
    const names = [
        ...OUTCOMES.filter(({ key }) => key === filters.outcome).map(({ label }) => label),
        ...single(filters.repo),
        ...options.sources.filter(({ value }) => value === filters.source).map(({ label }) => label),
    ];
    const clearMenu = () => filter({ outcome: '', repo: '', source: '' });
    const sections: MenuSection[] = [
        {
            key: 'fields',
            entries: [
                filterField({ key: 'outcome', label: 'Outcome', isSingle: true, options: OUTCOMES, picked: single(filters.outcome), onChange: ([outcome = '']) => filter({ outcome, reason: '', thread: '' }) }),
                filterField({ key: 'repo', label: 'Repository', isSingle: true, options: options.repos.map((repo) => ({ key: repo, label: repo, isMono: true })), picked: single(filters.repo), onChange: ([repo = '']) => filter({ repo }) }),
                filterField({ key: 'source', label: 'Source', isSingle: true, options: options.sources.map(({ value, label }) => ({ key: value, label })), picked: single(filters.source), onChange: ([source = '']) => filter({ source }) }),
            ],
        },
    ];

    return (
        <AppLayout>
            <Head title="Observations" />

            <PageHeader crumbs={['Observations']}>
                <div className="flex flex-wrap items-center gap-2">
                    <ObservationViews current="timeline" />
                    <ViewMenu title="Everything" sections={sections} filters={names} onClearFilters={clearMenu} testId="observations-view" />
                    <TextInput type="search" aria-label="Search observations" placeholder="Search" maxLength={100} value={search} onChange={(event) => searchFor(event.target.value)} className="w-44 max-md:w-full" />
                    {isFiltered && <Button variant="tertiary" icon={<FunnelX size={13} />} onClick={clear}>Clear</Button>}
                </div>
            </PageHeader>

            <div className="@container flex-1 overflow-auto">
                <div className="grid max-w-[1800px] gap-x-9 px-4 pb-12 sm:px-5 @4xl:grid-cols-[minmax(0,1fr)_272px]">
                    <aside className="pt-4 @4xl:order-2">
                        <div className="@4xl:sticky @4xl:top-4"><WeekSummary week={week} filters={values} onFilter={filter} /></div>
                    </aside>

                    <div className="@container min-w-0">
                        {days.length === 0 ? (
                            <div className="flex flex-col items-center gap-1 px-4 py-20 text-center text-[13px] text-muted" data-testid="observations-empty">
                                {isFiltered ? <FunnelX size={20} aria-hidden /> : <Eye size={20} aria-hidden />}
                                <p className="mt-2 text-[14px] font-medium text-body">{isFiltered ? 'Nothing matches these filters' : 'Nothing recorded yet'}</p>
                                <p>{isFiltered ? 'Try another repository or source, or clear the filters.' : 'Yak writes here each time it looks at a failure, an issue or an email and decides what to do.'}</p>
                                {isFiltered && <Button className="mt-3" onClick={clear}>Clear filters</Button>}
                            </div>
                        ) : (
                            <InfiniteScroll
                                preserveUrl
                                key={JSON.stringify(values)}
                                data="observations"
                                loading={() => <div className="flex items-center justify-center gap-2 py-4 text-[12px] text-muted"><Spinner size="sm" />Loading earlier days…</div>}
                            >
                                {days.map((day) => (
                                    <section key={day.key} data-testid="observation-day">
                                        <h2 className="sticky top-0 z-[2] bg-app pt-4 pb-2 pl-[68px] text-[15px] font-semibold tracking-tight @max-2xl:pl-2">{formatDayLabel(day.date.toISOString())}</h2>
                                        <ol className="relative before:absolute before:top-5 before:bottom-6 before:left-[84px] before:w-px before:bg-hair-strong @max-2xl:before:left-[24px]">
                                            {day.entries.map((entry) => (
                                                <ObservationEntry
                                                    key={entry.key}
                                                    entry={entry}
                                                    isOpen={entry.rows.some((row) => row.id === openRowId)}
                                                    onToggle={() => setOpenRowId((current) => (entry.rows.some((row) => row.id === current) ? null : entry.latest.id))}
                                                    className={entranceClass(entry.latest.id)}
                                                />
                                            ))}
                                        </ol>
                                    </section>
                                ))}
                            </InfiniteScroll>
                        )}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
