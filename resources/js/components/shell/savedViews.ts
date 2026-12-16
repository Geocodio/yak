import type { ThreadListFilter, ThreadListView } from '@/types/shell';

export type ListState = { filter: ThreadListFilter; sources: string[]; starters: string[]; repos: string[] };

function sameSet(a: string[], b: string[]): boolean {
    return a.length === b.length && a.every((item) => b.includes(item));
}

/** A view is showing when the list has its tab and exactly its filters, in any order. */
export function isShowing(view: ListState, current: ListState): boolean {
    return view.filter === current.filter && sameSet(view.sources, current.sources) && sameSet(view.starters, current.starters) && sameSet(view.repos, current.repos);
}

/** The views on the row, and the shared ones the person hid, which the save dialog lists to show again. */
export function splitViews(views: ThreadListView[]): { shown: ThreadListView[]; hidden: ThreadListView[] } {
    return { shown: views.filter((view) => !view.isHidden), hidden: views.filter((view) => view.isHidden) };
}
