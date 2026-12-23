import { TAB_LABELS } from '@/components/shell/listTab';
import { splitViews } from '@/components/shell/savedViews';
import { DAY_LABELS, NO_FILTERS, PULL_REQUEST_LABELS, pageFacets, type ThreadFilters } from '@/components/shell/threadFilters';
import { DETAIL_LABELS, GROUPING_LABELS, ORDER_LABELS, STATE_LABELS, starterLabel, type ThreadArrangement } from '@/components/shell/threadStates';
import { detailsSubmenu, filterField, filterSubmenu, groupSubmenu, sortSubmenu, type MenuSection, type Option } from '@/components/viewMenu/menuSpec';
import type { ThreadListData, ThreadListFilter, ThreadListOrder, ThreadListView, ThreadRowDetail } from '@/types/shell';

/** The key of "No owner", which the server lists with the starters. It narrows the list on its own, so it is a filter of its own. */
const NO_OWNER_KEY = 'no_owner';

const TABS: ThreadListFilter[] = ['mine', 'everyone', 'closed'];

const optionsOf = <T extends string>(labels: Record<T, string>) => (Object.keys(labels) as T[]).map((key) => ({ key, label: labels[key] }));

type Input = {
    /** The rows before the page narrows them, for the counts. */
    data: ThreadListData | null;
    tab: ThreadListFilter;
    activeView: ThreadListView | null;
    filters: ThreadFilters;
    arrangement: ThreadArrangement;
    /** False for an older server, which knows no groups to pick. */
    canArrange: boolean;
    viewerStarterKey: string | null;
    onTab: (tab: ThreadListFilter) => void;
    onView: (view: ThreadListView) => void;
    onFilters: (filters: ThreadFilters) => void;
    onArrange: (patch: Partial<ThreadArrangement>) => void;
};

/** The names of the filters that are on, as the title and the menu show them. */
export function filterNames(filters: ThreadFilters, data: ThreadListData | null, viewerStarterKey: string | null): string[] {
    const nameOf = (key: string) => (key.startsWith('name:') ? key.slice(5) : key);
    const starter = (key: string) => (key === NO_OWNER_KEY ? 'No owner' : starterLabel(key, data?.facets.starters.find((option) => option.key === key)?.name ?? nameOf(key), viewerStarterKey));

    return [
        ...filters.repos,
        ...filters.states.map((key) => STATE_LABELS[key]),
        ...filters.pullRequests.map((key) => (key === 'none' ? PULL_REQUEST_LABELS.none : key === 'failing' ? PULL_REQUEST_LABELS.failing : `${PULL_REQUEST_LABELS[key]} PR`)),
        ...filters.sources.map((key) => data?.facets.sources.find((option) => option.key === key)?.label ?? nameOf(key)),
        ...filters.starters.map(starter),
        ...filters.days.map((key) => DAY_LABELS[key]),
        ...(filters.isUnread ? ['Unread'] : []),
    ];
}

/** Everything in the sidebar's view menu but the entries that change a saved view. */
export function threadViewSections({ data, tab, activeView, filters, arrangement, canArrange, viewerStarterKey, onTab, onView, onFilters, onArrange }: Input): MenuSection[] {
    const saved = splitViews(data?.views ?? []).shown;
    const facets = data === null ? null : pageFacets(data, filters);
    const starters = (data?.facets.starters ?? []).map((starter): Option => ({ key: starter.key, label: starterLabel(starter.key, starter.name, viewerStarterKey), count: starter.count }));
    const owner = starters.find((option) => option.key === NO_OWNER_KEY);
    const isWithoutOwner = filters.starters.includes(NO_OWNER_KEY);
    const people = filters.starters.filter((key) => key !== NO_OWNER_KEY);
    const field = <K extends 'states' | 'pullRequests' | 'days'>(key: K, label: string, options: Option[]) => filterField({ key, label, options, picked: filters[key], onChange: (next) => onFilters({ ...filters, [key]: next }), testId: `thread-filter-${key}` });
    const fields = [
        field('states', 'State', (facets?.states ?? []).filter((option) => option.count > 0 || filters.states.includes(option.key))),
        field('pullRequests', 'Pull request', facets?.pullRequests ?? []),
        filterField({ key: 'repos', label: 'Repository', options: (data?.facets.repos ?? []).map((repo) => ({ key: repo.key, label: repo.key, count: repo.count, isMono: true, isWorking: repo.workingCount > 0 })), picked: filters.repos, onChange: (repos) => onFilters({ ...filters, repos }), testId: 'thread-filter-repo' }),
        filterField({ key: 'sources', label: 'Source', options: data?.facets.sources ?? [], picked: filters.sources, onChange: (sources) => onFilters({ ...filters, sources }), testId: 'thread-filter-source' }),
        filterField({ key: 'starters', label: 'Started by', options: starters.filter((option) => option.key !== NO_OWNER_KEY), picked: people, onChange: (next) => onFilters({ ...filters, starters: isWithoutOwner ? [...next, NO_OWNER_KEY] : next }), testId: 'thread-filter-starter' }),
        field('days', 'Last activity', facets?.days ?? []),
    ];

    return [
        {
            key: 'views',
            picks: 'one',
            entries: TABS.map((key) => ({ kind: 'choice', key, label: TAB_LABELS[key], isPicked: activeView === null && tab === key, onSelect: () => onTab(key), closes: true, testId: `thread-filter-${key}` })),
        },
        ...(saved.length > 0
            ? [
                  {
                      key: 'saved',
                      title: 'Saved',
                      picks: 'one' as const,
                      entries: saved.map((view) => ({ kind: 'choice' as const, key: `${view.id}`, label: view.name, note: view.isShared ? 'Team' : undefined, isPicked: activeView?.id === view.id, onSelect: () => onView(view), closes: true, testId: `thread-view-pick-${view.id}` })),
                  },
              ]
            : []),
        {
            key: 'arrange',
            entries: [
                filterSubmenu({
                    fields,
                    switches: [
                        { kind: 'choice', key: 'unread', label: 'Unread', count: facets?.unread, isPicked: filters.isUnread, onSelect: () => onFilters({ ...filters, isUnread: !filters.isUnread }), testId: 'thread-filter-unread' },
                        ...(owner || isWithoutOwner
                            ? [{ kind: 'choice' as const, key: NO_OWNER_KEY, label: 'No owner', count: owner?.count ?? 0, isPicked: isWithoutOwner, onSelect: () => onFilters({ ...filters, starters: isWithoutOwner ? people : [...people, NO_OWNER_KEY] }), testId: 'thread-filter-owner-no_owner' }]
                            : []),
                    ],
                    active: filterNames(filters, data, viewerStarterKey),
                    onClear: () => onFilters(NO_FILTERS),
                }),
                ...(canArrange
                    ? [
                          groupSubmenu({
                              options: optionsOf(GROUPING_LABELS),
                              group: arrangement.grouping === 'none' ? null : arrangement.grouping,
                              subgroup: arrangement.subgroup,
                              onChange: ({ group, subgroup }) => onArrange({ grouping: group ?? 'none', subgroup }),
                          }),
                          sortSubmenu({ options: optionsOf(ORDER_LABELS), picked: arrangement.order, onChange: (order) => onArrange({ order: order as ThreadListOrder }) }),
                          detailsSubmenu<ThreadRowDetail>({ label: 'Row details', options: optionsOf(DETAIL_LABELS), shown: arrangement.details, onChange: (details) => onArrange({ details }) }),
                      ]
                    : []),
            ],
        },
    ];
}
