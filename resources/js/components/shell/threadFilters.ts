import { STATE_LABELS, STATE_ORDER, stateOf } from './threadStates.ts';
import type { ThreadListData, ThreadListRow, ViewerState } from '@/types/shell';

export type PullRequestKind = 'open' | 'draft' | 'failing' | 'merged' | 'closed' | 'none';
export type DayKey = ThreadListRow['group'];

/** What the list is narrowed to. The server applies the first three; the page applies the rest to the rows it has. */
export type ThreadFilters = {
    repos: string[];
    sources: string[];
    starters: string[];
    states: ViewerState[];
    pullRequests: PullRequestKind[];
    days: DayKey[];
    isUnread: boolean;
};

export const NO_FILTERS: ThreadFilters = { repos: [], sources: [], starters: [], states: [], pullRequests: [], days: [], isUnread: false };

export const PULL_REQUEST_LABELS: Record<PullRequestKind, string> = { open: 'Open', draft: 'Draft', failing: 'Checks failing', merged: 'Merged', closed: 'Closed', none: 'No pull request' };
export const DAY_LABELS: Record<DayKey, string> = { today: 'Today', this_week: 'This week', older: 'Older' };

const strings = (value: unknown): string[] => (Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : []);
const known = <T extends string>(value: unknown, labels: Record<T, string>): T[] => strings(value).filter((item): item is T => item in labels);

/** The filters out of stored text or a saved view, without what this release does not know. */
export function readFilters(stored: unknown): ThreadFilters {
    const value = (typeof stored === 'object' && stored !== null ? stored : {}) as Record<string, unknown>;

    return {
        repos: strings(value.repos),
        sources: strings(value.sources),
        starters: strings(value.starters),
        states: known(value.states, STATE_LABELS),
        pullRequests: known(value.pullRequests, PULL_REQUEST_LABELS),
        days: known(value.days, DAY_LABELS),
        isUnread: value.isUnread === true,
    };
}

/** The pull request filters a row fits. A main row holds the pull requests of its sub-threads too, so it can fit several. */
export function pullRequestKinds(row: ThreadListRow): PullRequestKind[] {
    if (row.pullRequests.length === 0) {
        return ['none'];
    }

    return [...new Set(row.pullRequests.flatMap((pullRequest): PullRequestKind[] => [pullRequest.state, ...(pullRequest.ciStatus === 'failing' && (pullRequest.state === 'open' || pullRequest.state === 'draft') ? (['failing'] as const) : [])]))];
}

/** Does the row fit the filters the page applies? `except` leaves one out, for the counts beside its own values. */
function fits(row: ThreadListRow, filters: ThreadFilters, except?: keyof ThreadFilters): boolean {
    return (
        (except === 'states' || filters.states.length === 0 || filters.states.includes(stateOf(row))) &&
        (except === 'pullRequests' || filters.pullRequests.length === 0 || pullRequestKinds(row).some((kind) => filters.pullRequests.includes(kind))) &&
        (except === 'days' || filters.days.length === 0 || filters.days.includes(row.group)) &&
        (except === 'isUnread' || !filters.isUnread || row.isUnread)
    );
}

/** The list with only the rows that fit. A pull request without a thread has a repository and nothing else to filter on. */
export function narrowList(data: ThreadListData, filters: ThreadFilters): ThreadListData {
    const keep = (rows: ThreadListRow[]) => rows.filter((row) => fits(row, filters));
    const { repos, ...others } = filters;
    const hasOthers = Object.values(others).some((value) => (Array.isArray(value) ? value.length > 0 : value));

    return {
        ...data,
        starred: keep(data.starred),
        needsYou: keep(data.needsYou),
        threads: keep(data.threads),
        ...(data.merged && { merged: keep(data.merged) }),
        ...(data.snoozed && { snoozed: keep(data.snoozed) }),
        ...(data.needsOwner && { needsOwner: keep(data.needsOwner) }),
        ...(data.errorFixes && { errorFixes: data.errorFixes.filter((row) => fits(row, filters)), quietErrorCount: hasOthers ? 0 : data.quietErrorCount }),
        ...(data.unthreadedPullRequests && {
            unthreadedPullRequests: { ...data.unthreadedPullRequests, items: hasOthers ? [] : data.unthreadedPullRequests.items.filter((item) => repos.length === 0 || repos.includes(item.repo)) },
        }),
    };
}

/** How many rows each value would show, given the other filters. */
export function pageFacets(data: ThreadListData, filters: ThreadFilters) {
    const rows = [...new Map([...data.starred, ...data.needsYou, ...data.threads, ...(data.merged ?? []), ...(data.needsOwner ?? []), ...(data.errorFixes ?? []), ...(data.snoozed ?? [])].map((row) => [row.id, row])).values()];
    const count = (field: keyof ThreadFilters, has: (row: ThreadListRow) => boolean) => rows.filter((row) => fits(row, filters, field) && has(row)).length;

    return {
        states: STATE_ORDER.map((key) => ({ key, label: STATE_LABELS[key], count: count('states', (row) => stateOf(row) === key) })),
        pullRequests: (Object.keys(PULL_REQUEST_LABELS) as PullRequestKind[]).map((key) => ({ key, label: PULL_REQUEST_LABELS[key], count: count('pullRequests', (row) => pullRequestKinds(row).includes(key)) })),
        days: (Object.keys(DAY_LABELS) as DayKey[]).map((key) => ({ key, label: DAY_LABELS[key], count: count('days', (row) => row.group === key) })),
        unread: count('isUnread', (row) => row.isUnread),
    };
}
