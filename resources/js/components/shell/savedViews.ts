import { asListTab } from './listTab.ts';
import { NO_FILTERS, readFilters, type ThreadFilters } from './threadFilters.ts';
import { DEFAULT_ARRANGEMENT, readArrangement, type ThreadArrangement } from './threadStates.ts';
import type { ThreadListFilter, ThreadListView } from '@/types/shell';

/** The list as it shows: its tab, its filters and its arrangement. */
export type ListState = { tab: ThreadListFilter; filters: ThreadFilters; arrangement: ThreadArrangement };

/** What a saved view shows. A view from before it kept an arrangement takes the one the person has. */
export function stateOfView(view: ThreadListView, own: ThreadArrangement): ListState {
    return {
        tab: asListTab(view.filter) ?? 'mine',
        filters: readFilters({ ...view.options, sources: view.sources, starters: view.starters, repos: view.repos }),
        arrangement: view.grouping == null ? own : readArrangement({ ...view.options, grouping: view.grouping }, view.options == null ? own : DEFAULT_ARRANGEMENT),
    };
}

/** The fields of the save request for the list as it shows. */
export function viewFields({ tab, filters: { sources, starters, repos, ...filters }, arrangement: { grouping, ...arrangement } }: ListState) {
    return { filter: tab, sources, starters, repos, grouping, options: { ...filters, ...arrangement } };
}

const comparable = (value: unknown): unknown => (Array.isArray(value) ? [...value].sort() : value);

/** Whether the two show the same, whatever the order in which the filters were picked. */
export function isSameState(a: ListState, b: ListState): boolean {
    const flat = (state: ListState) => JSON.stringify([state.tab, ...Object.keys(NO_FILTERS).map((key) => comparable(state.filters[key as keyof ThreadFilters])), ...Object.keys(DEFAULT_ARRANGEMENT).map((key) => comparable(state.arrangement[key as keyof ThreadArrangement]))]);

    return flat(a) === flat(b);
}

/** The views in the menu, and the shared ones the person hid, which the save dialog lists to show again. */
export function splitViews(views: ThreadListView[]): { shown: ThreadListView[]; hidden: ThreadListView[] } {
    return { shown: views.filter((view) => !view.isHidden), hidden: views.filter((view) => view.isHidden) };
}
