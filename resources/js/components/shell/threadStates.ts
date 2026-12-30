import { isRepositorySlug } from '../../threads/workspaceRepository.ts';
import { sortErrors } from '../errorFixes/errorFixes.ts';
import type { ProjectRef } from '@/types/projects';
import type { ThreadListData, ThreadListGrouping, ThreadListOrder, ThreadListRow, ThreadRowDetail, UnthreadedPullRequest, ViewerState } from '@/types/shell';

/** Highest priority first: the order of the starred rows and of the State filter. */
export const STATE_ORDER: ViewerState[] = ['needs_you', 'review_for_you', 'ready_to_merge', 'your_turn', 'teleported', 'working', 'checks_running', 'waiting_on_others', 'merged', 'closed'];

export const STATE_LABELS: Record<ViewerState, string> = {
    needs_you: 'Needs you',
    review_for_you: 'Review for you',
    ready_to_merge: 'Ready to merge',
    your_turn: 'Your turn',
    teleported: 'Teleported',
    working: 'Working',
    checks_running: 'Checks running',
    waiting_on_others: 'Waiting on others',
    merged: 'Merged',
    closed: 'Closed',
};

type StateGroup = 'needs_you' | 'turn' | 'in_progress' | 'teleported' | 'waiting_on_others' | 'merged' | 'closed' | 'dust';

/**
 * The groups of the list, in their order: they say who does the next step, and the row says which one. States that ask
 * the same of a person share a group, under a key of its own, so a group folded under an old key hides nothing new.
 */
const STATE_GROUPS: Record<StateGroup, string> = {
    needs_you: 'Needs you',
    turn: 'Your turn',
    in_progress: 'In progress',
    teleported: 'On your computer',
    waiting_on_others: 'Waiting on others',
    merged: 'Done',
    closed: 'Closed',
    dust: 'Collecting dust',
};

const GROUP_OF_STATE: Record<ViewerState, StateGroup> = {
    needs_you: 'needs_you',
    review_for_you: 'turn',
    ready_to_merge: 'turn',
    your_turn: 'turn',
    teleported: 'teleported',
    working: 'in_progress',
    checks_running: 'in_progress',
    waiting_on_others: 'waiting_on_others',
    merged: 'merged',
    closed: 'closed',
};

/** The groups below the line at the end of the list: nothing in them asks the person for a step. */
const ASIDE: string[] = ['merged', 'closed', 'dust'] satisfies StateGroup[];

/** What a thread that nobody owns says in place of its state: that state is the one its owner would see. */
export const NO_OWNER_LABEL = 'Without an owner';

/** The colour of the words about a state; the other states stay quiet. */
export const STATE_LINE_TONE: Partial<Record<ViewerState, string>> = { needs_you: 'text-accent-text', review_for_you: 'text-accent-text', ready_to_merge: 'text-ok', working: 'text-info' };

/** Groups that start folded until the person opens them. */
export const DEFAULT_COLLAPSED = ['state:merged'];

/** How the list is laid out: one or two levels of groups, the order inside them, and what a row shows besides its title. */
export type ThreadArrangement = { grouping: ThreadListGrouping; subgroup: Exclude<ThreadListGrouping, 'none'> | null; order: ThreadListOrder; details: ThreadRowDetail[] };

export const GROUPING_LABELS: Record<Exclude<ThreadListGrouping, 'none'>, string> = { state: 'State', date: 'Last activity', repo: 'Repository', source: 'Source', starter: 'Started by', project: 'Project' };
export const ORDER_LABELS: Record<ThreadListOrder, string> = { newest: 'Newest first', activity: 'Latest activity', title: 'A to Z' };
export const DETAIL_LABELS: Record<ThreadRowDetail, string> = { source: 'Source', status: 'What happens', repo: 'Repository', pull_request: 'Pull request', starter: 'Started by', time: 'Time' };

export const DEFAULT_ARRANGEMENT: ThreadArrangement = { grouping: 'state', subgroup: null, order: 'newest', details: ['status', 'pull_request', 'starter'] };

/** An arrangement out of what was stored; a part that is missing or unknown comes from `fallback`. */
export function readArrangement(stored: Record<string, unknown>, fallback: ThreadArrangement = DEFAULT_ARRANGEMENT): ThreadArrangement {
    const { grouping: storedGrouping, subgroup: storedSubgroup, order, details } = stored;
    const grouping = storedGrouping === 'none' || (typeof storedGrouping === 'string' && storedGrouping in GROUPING_LABELS) ? (storedGrouping as ThreadListGrouping) : fallback.grouping;
    const subgroup = storedSubgroup === null || (typeof storedSubgroup === 'string' && storedSubgroup in GROUPING_LABELS) ? (storedSubgroup as ThreadArrangement['subgroup']) : fallback.subgroup;

    return {
        grouping,
        subgroup: grouping === 'none' || subgroup === grouping ? null : subgroup,
        order: typeof order === 'string' && order in ORDER_LABELS ? (order as ThreadListOrder) : fallback.order,
        details: Array.isArray(details) ? details.filter((detail): detail is ThreadRowDetail => detail in DETAIL_LABELS) : fallback.details,
    };
}

/** The label for a starter: "You" for the viewer, "Yak (no person)" for Yak, otherwise its name. */
export function starterLabel(key: string, name: string, viewerStarterKey: string | null): string {
    return key === viewerStarterKey ? 'You' : key === 'yak' ? 'Yak (no person)' : name;
}

export type ListGroup = {
    /** The stored collapse key, such as `state:needs_you` or `date:older`. */
    key: string;
    /** The test id suffix, such as `needs-you`. */
    slug: string;
    title: string;
    rows: ThreadListRow[];
    /** The rows under the second level, when there is one. */
    parts?: { key: string; title: string; isMono: boolean; rows: ThreadListRow[] }[];
    /** The project whose threads these are, under the grouping by project. */
    project?: ProjectRef;
    /** The title is a repository name. */
    isMono?: boolean;
    pullRequests: UnthreadedPullRequest[];
    /** Stands below the line at the end of the list: nothing in it asks the person for a step. */
    isAside?: boolean;
    /** Nobody owns its threads, so each row offers to claim it. */
    isClaimable?: boolean;
    /** Folded until the person opens it: its key is stored while it is open, not while it is folded. */
    startsFolded?: boolean;
    /** The group of the errors only: how many more are open with nothing to merge. */
    quietCount?: number;
};

/** A row's state, also for a row an older server sent without one. */
export function stateOf(row: Pick<ThreadListRow, 'viewerState' | 'needsYouReason' | 'status'>): ViewerState {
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

const COMPARE: Record<ThreadListOrder, (a: ThreadListRow, b: ThreadListRow) => number> = {
    newest: (a, b) => time(b) - time(a),
    activity: (a, b) => (Date.parse(b.lastActivityAt ?? '') || 0) - (Date.parse(a.lastActivityAt ?? '') || 0),
    title: (a, b) => a.title.localeCompare(b.title),
};

const DAYS: Record<ThreadListRow['group'], string> = { today: 'Today', this_week: 'This week', older: 'Older' };
const NO_REPOSITORY = 'No repository';
const NO_PROJECT = 'No project';

/** The group a row falls in at one level: its stored key and its title. */
function placeOf(row: ThreadListRow, grouping: Exclude<ThreadListGrouping, 'none'>, viewerStarterKey: string | null): { key: string; title: string } {
    switch (grouping) {
        case 'state': {
            const key = row.isDusty === true ? 'dust' : GROUP_OF_STATE[stateOf(row)];

            return { key, title: STATE_GROUPS[key] };
        }
        case 'date':
            return { key: row.group, title: DAYS[row.group] };
        case 'repo':
            return isRepositorySlug(row.repo) ? { key: row.repo, title: row.repo } : { key: 'none', title: NO_REPOSITORY };
        case 'source':
            return { key: row.source.key, title: row.source.label };
        case 'starter':
            return { key: row.starter.key, title: starterLabel(row.starter.key, row.starter.name, viewerStarterKey) };
        case 'project':
            return row.project === undefined ? { key: 'none', title: NO_PROJECT } : { key: row.project.id, title: row.project.name };
    }
}

/** The groups whose order means something; the others go by their title, with yourself first, and "No repository", a closed project and "No project" last. */
const FIXED_ORDER: Partial<Record<ThreadListGrouping, string[]>> = { state: Object.keys(STATE_GROUPS), date: Object.keys(DAYS) };

/** Threads that merged today and older ones that stay open share a group, so its title says today only when that is true of all. */
const isDoneToday = (key: string, rows: ThreadListRow[]): boolean => key === 'merged' && rows.every((row) => (row.idleDays ?? 0) < 1);

function split(rows: ThreadListRow[], grouping: Exclude<ThreadListGrouping, 'none'>, viewerStarterKey: string | null): { key: string; title: string; isMono: boolean; rows: ThreadListRow[] }[] {
    const places = new Map<string, { key: string; title: string; isMono: boolean; rows: ThreadListRow[] }>();
    for (const row of rows) {
        const { key, title } = placeOf(row, grouping, viewerStarterKey);
        const place = places.get(key) ?? { key, title, isMono: grouping === 'repo' && title !== NO_REPOSITORY, rows: [] };
        place.rows.push(row);
        places.set(key, place);
    }
    const fixed = FIXED_ORDER[grouping];
    const rank = (key: string) => (fixed ? fixed.indexOf(key) : grouping === 'starter' && key === viewerStarterKey ? -1 : key === 'none' && (grouping === 'repo' || grouping === 'project') ? 2 : grouping === 'project' && places.get(key)?.rows[0].project?.isClosed === true ? 1 : 0);

    return [...places.values()].map((place) => (grouping === 'state' && isDoneToday(place.key, place.rows) ? { ...place, title: 'Done today' } : place)).sort((a, b) => rank(a.key) - rank(b.key) || a.title.localeCompare(b.title));
}

const slugOf = (key: string): string => key.replaceAll('_', '-');

function group(grouping: ThreadListGrouping, key: string, title: string, rows: ThreadListRow[]): ListGroup {
    return { key: `${grouping}:${key}`, slug: slugOf(key), title, rows, pullRequests: [], isAside: grouping === 'state' && ASIDE.includes(key) };
}

function pullRequestGroup(data: ThreadListData, grouping: ThreadListGrouping): ListGroup {
    return { ...group(grouping, 'pull_requests', 'Your PRs without a thread', []), pullRequests: data.unthreadedPullRequests?.items ?? [] };
}

/** A group at the end of every grouping, folded until the person opens it. One key for them all, so it stays as the person left it. */
function foldedGroup(key: string, title: string, rows: ThreadListRow[] = []): ListGroup {
    return { ...group('none', key, title, rows), key: `open:${key}`, isAside: true, startsFolded: true };
}

/** Every row once, outside Starred: the server's order, which is the newest thread first. */
function unstarredRows(data: ThreadListData): ThreadListRow[] {
    const seen = new Set(data.starred.map((row) => row.id));

    return [...data.needsYou, ...data.threads, ...(data.merged ?? [])].filter((row) => !seen.has(row.id) && seen.add(row.id));
}

/** The groups of the list in their order, empty ones left out. */
export function listGroups(data: ThreadListData, { grouping, subgroup, order }: Pick<ThreadArrangement, 'grouping' | 'subgroup' | 'order'>, viewerStarterKey: string | null = null): ListGroup[] {
    const rows = unstarredRows(data).sort(COMPARE[order]);
    const own: ListGroup[] =
        grouping === 'none'
            ? [group('none', 'all', 'Threads', rows)]
            : split(rows, grouping, viewerStarterKey).map((place) => ({
                  ...group(grouping, place.key, place.title, place.rows),
                  isMono: place.isMono,
                  ...(grouping === 'project' && { project: place.rows[0].project }),
                  ...(subgroup !== null && { parts: split(place.rows, subgroup, viewerStarterKey) }),
              }));

    return [
        group(grouping, 'starred', 'Starred', sortByState(data.starred)),
        ...own.filter((candidate) => !candidate.isAside),
        pullRequestGroup(data, grouping),
        ...own.filter((candidate) => candidate.isAside),
        // In the order they come back.
        foldedGroup('snoozed', 'Snoozed', data.snoozed),
        // For everybody on the team, so they stand below what is the person's own.
        { ...foldedGroup('no_owner', NO_OWNER_LABEL, data.needsOwner), isClaimable: true },
        { ...foldedGroup('error_fixes', 'Observations', sortErrors(data.errorFixes ?? [])), quietCount: data.quietErrorCount ?? 0 },
    ].filter((candidate) => candidate.rows.length + candidate.pullRequests.length + (candidate.quietCount ?? 0) > 0);
}

/** How many threads Yak works on while nothing waits for the person; null while something does. */
export function calmCount(groups: ListGroup[]): number | null {
    const states = groups.filter((candidate) => !candidate.isAside).flatMap((candidate) => candidate.rows.map((row) => GROUP_OF_STATE[stateOf(row)]));

    return states.includes('needs_you') || states.includes('turn') ? null : states.filter((state) => state === 'in_progress').length;
}

/** The groups an older server's list had, which sends no states: Needs you sits above the day groups. */
export function legacyGroups(data: ThreadListData): ListGroup[] {
    const day = (key: ThreadListRow['group'], title: string) => group('date', key, title, data.threads.filter((row) => row.group === key));

    return [group('date', 'starred', 'Starred', data.starred), group('date', 'needs_you', 'Needs you', data.needsYou), day('today', 'Today'), day('this_week', 'This week'), day('older', 'Older')].filter((candidate) => candidate.rows.length > 0);
}

/** Is the group folded, given the keys the person toggled? */
export function isFolded(candidate: ListGroup, collapsed: string[]): boolean {
    return collapsed.includes(candidate.key) !== (candidate.startsFolded === true);
}

/** The collapsed set after the person toggles one group. */
export function toggleCollapsed(collapsed: string[], key: string): string[] {
    return collapsed.includes(key) ? collapsed.filter((item) => item !== key) : [...collapsed, key];
}

/** The number on the Threads badge: Needs you plus Review for you, or Needs you from an older server. */
export function badgeCount(nav: { needsYouCount: number; attentionCount?: number } | null | undefined, list?: ThreadListData | null): number | undefined {
    return nav?.attentionCount ?? list?.attentionCount ?? nav?.needsYouCount;
}
