import type { ThreadListData, ThreadListGrouping, ThreadListRow, UnthreadedPullRequest, ViewerState } from '@/types/shell';

/** Highest priority first: the order of the state groups and of the starred rows. */
export const STATE_ORDER: ViewerState[] = ['needs_you', 'review_for_you', 'ready_to_merge', 'your_turn', 'working', 'checks_running', 'waiting_on_others', 'merged', 'closed'];

export const STATE_LABELS: Record<ViewerState, string> = {
    needs_you: 'Needs you',
    review_for_you: 'Review for you',
    ready_to_merge: 'Ready to merge',
    your_turn: 'Your turn',
    working: 'Working',
    checks_running: 'Checks running',
    waiting_on_others: 'Waiting on others',
    merged: 'Merged',
    closed: 'Closed',
};

/** What a thread that nobody owns says in place of its state: that state is the one its owner would see. */
export const NEEDS_OWNER_LABEL = 'Needs an owner';

/** The colour of the words about a state; the other states stay quiet. */
export const STATE_LINE_TONE: Partial<Record<ViewerState, string>> = { needs_you: 'text-accent-text', review_for_you: 'text-accent-text', ready_to_merge: 'text-ok', working: 'text-info' };

/** Groups that start folded until the person opens them. */
export const DEFAULT_COLLAPSED = ['state:merged'];

export type ListGroup = {
    /** The stored collapse key, such as `state:needs_you` or `date:older`. */
    key: string;
    /** The test id suffix, such as `needs-you`. */
    slug: string;
    title: string;
    rows: ThreadListRow[];
    pullRequests: UnthreadedPullRequest[];
    /** Its count wears the accent colour: the groups the badge counts. */
    isLoud: boolean;
    /** Nobody owns its threads, so each row offers to claim it. */
    isClaimable?: boolean;
};

/** A row's state, also for a row an older server sent without one. */
export function stateOf(row: ThreadListRow): ViewerState {
    if (row.viewerState !== undefined) {
        return row.viewerState;
    }
    if (row.needsYouReason !== null) {
        return 'needs_you';
    }

    return row.status === 'running' ? 'working' : row.status === 'closed' ? 'closed' : 'your_turn';
}

/** What holds a row's place: the start of an open thread, so new activity never moves it, and the last activity of a closed one. */
const time = (row: ThreadListRow): number => Date.parse(row.startedAt ?? row.lastActivityAt ?? '') || 0;

/** State priority first, then the newest thread. */
export function sortByState(rows: ThreadListRow[]): ThreadListRow[] {
    return [...rows].sort((a, b) => STATE_ORDER.indexOf(stateOf(a)) - STATE_ORDER.indexOf(stateOf(b)) || time(b) - time(a));
}

/** Newest thread first: a day group mixes the rows of every state. */
const byNewest = (rows: ThreadListRow[]): ThreadListRow[] => [...rows].sort((a, b) => time(b) - time(a));

const slugOf = (key: string): string => key.replaceAll('_', '-');

function group(grouping: ThreadListGrouping, key: string, title: string, rows: ThreadListRow[], isLoud = false): ListGroup {
    return { key: `${grouping}:${key}`, slug: slugOf(key), title, rows, pullRequests: [], isLoud };
}

function pullRequestGroup(data: ThreadListData, grouping: ThreadListGrouping): ListGroup {
    return { key: `${grouping}:pull_requests`, slug: 'pull-requests', title: 'Your PRs without a thread', rows: [], pullRequests: data.unthreadedPullRequests?.items ?? [], isLoud: false };
}

/** Threads that nobody owns, for everybody on the team. Its count stays quiet, as the badge leaves them out. */
function needsOwnerGroup(data: ThreadListData, grouping: ThreadListGrouping): ListGroup {
    return { ...group(grouping, 'needs_owner', NEEDS_OWNER_LABEL, data.needsOwner ?? []), isClaimable: true };
}

/** Every row once, outside Starred: the server's order, which is the newest thread first. */
function unstarredRows(data: ThreadListData): ThreadListRow[] {
    const seen = new Set(data.starred.map((row) => row.id));

    return [...data.needsYou, ...data.threads, ...(data.merged ?? [])].filter((row) => !seen.has(row.id) && seen.add(row.id));
}

/** The groups of the list in their order, empty ones left out. */
export function listGroups(data: ThreadListData, grouping: ThreadListGrouping): ListGroup[] {
    const rows = unstarredRows(data);
    const groups =
        grouping === 'state'
            ? [
                  group('state', 'starred', 'Starred', sortByState(data.starred)),
                  ...STATE_ORDER.flatMap((state) => [
                      group(
                          'state',
                          state,
                          STATE_LABELS[state],
                          rows.filter((row) => row.isDusty !== true && stateOf(row) === state),
                          state === 'needs_you' || state === 'review_for_you',
                      ),
                      ...(state === 'review_for_you' ? [needsOwnerGroup(data, 'state')] : []),
                  ]),
                  group('state', 'dust', 'Collecting dust', rows.filter((row) => row.isDusty === true)),
                  pullRequestGroup(data, 'state'),
              ]
            : [
                  group('date', 'starred', 'Starred', sortByState(data.starred)),
                  needsOwnerGroup(data, 'date'),
                  group('date', 'today', 'Today', byNewest(rows.filter((row) => row.group === 'today'))),
                  group('date', 'this_week', 'This week', byNewest(rows.filter((row) => row.group === 'this_week'))),
                  group('date', 'older', 'Older', byNewest(rows.filter((row) => row.group === 'older'))),
                  pullRequestGroup(data, 'date'),
              ];

    return groups.filter((candidate) => candidate.rows.length + candidate.pullRequests.length > 0);
}

/** The groups an older server's list had, which sends no states: Needs you sits above the day groups. */
export function legacyGroups(data: ThreadListData): ListGroup[] {
    const day = (key: ThreadListRow['group'], title: string) => group('date', key, title, data.threads.filter((row) => row.group === key));

    return [group('date', 'starred', 'Starred', data.starred), group('date', 'needs_you', 'Needs you', data.needsYou, true), day('today', 'Today'), day('this_week', 'This week'), day('older', 'Older')].filter((candidate) => candidate.rows.length > 0);
}

/** The collapsed set after the person toggles one group. */
export function toggleCollapsed(collapsed: string[], key: string): string[] {
    return collapsed.includes(key) ? collapsed.filter((item) => item !== key) : [...collapsed, key];
}

/** Each row's group, by row id. */
function placement(data: ThreadListData, grouping: ThreadListGrouping): Map<string, string> {
    return new Map(listGroups(data, grouping).flatMap((candidate) => candidate.rows.map((row) => [row.id, candidate.key] as const)));
}

/** True when a row on screen before and after the change sits in another group, so the list animates the move. */
export function movesRows(before: ThreadListData | null, after: ThreadListData | null, grouping: ThreadListGrouping): boolean {
    if (before === null || after === null) {
        return false;
    }
    const old = placement(before, grouping);

    return [...placement(after, grouping)].some(([id, key]) => old.has(id) && old.get(id) !== key);
}

function rowIds(data: ThreadListData): Set<string> {
    return new Set([...data.starred, ...data.needsYou, ...(data.needsOwner ?? []), ...data.threads, ...(data.merged ?? [])].map((row) => row.id));
}

/** The rows a refresh brought onto the list, such as a thread just started, so each can arrive with a short motion. */
export function arrivedRows(before: ThreadListData | null, after: ThreadListData | null): string[] {
    if (before === null || after === null) {
        return [];
    }
    const old = rowIds(before);

    return [...rowIds(after)].filter((id) => !old.has(id));
}

/** The number on the Threads badge: Needs you plus Review for you, or Needs you from an older server. */
export function badgeCount(nav: { needsYouCount: number; attentionCount?: number } | null | undefined, list?: ThreadListData | null): number | undefined {
    return nav?.attentionCount ?? list?.attentionCount ?? nav?.needsYouCount;
}
