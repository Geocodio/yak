import { PRIORITIES, isDone, isReadyToStart } from './linearTickets.ts';
import type { LinearTeam, LinearTicket } from '@/types/linear';

export type TicketGrouping = 'status' | 'cycle' | 'project' | 'priority' | 'label' | 'team';
export type TicketOrder = 'priority' | 'newest' | 'updated' | 'title';
export type TicketDetail = 'priority' | 'labels' | 'points' | 'project' | 'cycle' | 'pull_request';
export type TicketFilterKey = 'statuses' | 'priorities' | 'labels' | 'projects' | 'teams' | 'pullRequests';
export type TicketFilters = Record<TicketFilterKey, string[]> & { hasThread: boolean };

/** How a person laid the tickets out. Mirrors App\Support\LinearTicketListOptions. */
export type TicketView = { group: TicketGrouping | null; subgroup: TicketGrouping | null; order: TicketOrder; details: TicketDetail[]; collapsed: string[]; filters: TicketFilters };

export const GROUPING_LABELS: Record<TicketGrouping, string> = { status: 'Status', cycle: 'Cycle', project: 'Project', priority: 'Priority', label: 'Label', team: 'Team' };
export const ORDER_LABELS: Record<TicketOrder, string> = { priority: 'Priority', newest: 'Newest first', updated: 'Latest change', title: 'A to Z' };
export const DETAIL_LABELS: Record<TicketDetail, string> = { priority: 'Priority', labels: 'Labels', points: 'Points', project: 'Project', cycle: 'Cycle', pull_request: 'Pull requests' };
const PULL_REQUEST_LABELS: Record<string, string> = { open: 'Open', draft: 'Draft', merged: 'Merged', closed: 'Closed', unknown: 'State not known', none: 'No pull request' };

export const NO_FILTERS: TicketFilters = { statuses: [], priorities: [], labels: [], projects: [], teams: [], pullRequests: [], hasThread: false };
export const DEFAULT_VIEW: TicketView = { group: 'status', subgroup: 'cycle', order: 'priority', details: ['priority', 'labels', 'points', 'pull_request'], collapsed: [], filters: NO_FILTERS };

/** No label, project or cycle. Not an empty string: the server reads that as null and refuses the filter. */
const NONE = '__none__';

type Value = { key: string; label: string };

const teamName = (teams: LinearTeam[], key: string): string => teams.find((team) => team.key === key)?.name ?? key;

/** The values a ticket has for each filter: a ticket with two labels has two. */
const FIELDS: Record<TicketFilterKey, { label: string; valuesOf: (ticket: LinearTicket, teams: LinearTeam[]) => Value[] }> = {
    statuses: { label: 'Status', valuesOf: ({ stateName }) => [{ key: stateName, label: stateName }] },
    priorities: { label: 'Priority', valuesOf: ({ priority }) => [{ key: `${priority}`, label: PRIORITIES[priority] ?? 'No priority' }] },
    labels: { label: 'Label', valuesOf: ({ labels }) => (labels.length === 0 ? [{ key: NONE, label: 'No label' }] : labels.map(({ name }) => ({ key: name, label: name }))) },
    projects: { label: 'Project', valuesOf: ({ projectName }) => [projectName === null ? { key: NONE, label: 'No project' } : { key: projectName, label: projectName }] },
    teams: { label: 'Team', valuesOf: ({ teamKey }, teams) => [{ key: teamKey, label: teamName(teams, teamKey) }] },
    pullRequests: { label: 'Pull request', valuesOf: ({ pullRequests }) => [...new Set(pullRequests.length === 0 ? ['none'] : pullRequests.map(({ state }) => state ?? 'unknown'))].map((key) => ({ key, label: PULL_REQUEST_LABELS[key] })) },
};

export const FILTER_FIELDS = (Object.keys(FIELDS) as TicketFilterKey[]).map((key) => ({ key, label: FIELDS[key].label }));

const strings = (value: unknown): string[] => (Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : []);
const oneOf = <T extends string>(value: unknown, labels: Record<T, string>): value is T => typeof value === 'string' && value in labels;

/** The view out of what the account stored, with the usual view for each part that is missing or that this release does not know. */
export function readTicketView(stored: Record<string, unknown>): TicketView {
    const filters = (typeof stored.filters === 'object' && stored.filters !== null ? stored.filters : {}) as Record<string, unknown>;
    const level = (value: unknown, usual: TicketGrouping | null) => (value === null || oneOf(value, GROUPING_LABELS) ? value : usual);
    const group = level(stored.group, DEFAULT_VIEW.group);
    const subgroup = level(stored.subgroup, DEFAULT_VIEW.subgroup);

    return {
        group,
        subgroup: group === null || subgroup === group ? null : subgroup,
        order: oneOf(stored.order, ORDER_LABELS) ? stored.order : DEFAULT_VIEW.order,
        details: Array.isArray(stored.details) ? stored.details.filter((detail): detail is TicketDetail => oneOf(detail, DETAIL_LABELS)) : DEFAULT_VIEW.details,
        collapsed: strings(stored.collapsed),
        filters: { ...(Object.fromEntries(FILTER_FIELDS.map(({ key }) => [key, strings(filters[key])])) as Record<TicketFilterKey, string[]>), hasThread: filters.hasThread === true },
    };
}

/** Whether the ticket fits the filters. `except` leaves one out, for the counts beside its own values. */
function fits(ticket: LinearTicket, filters: TicketFilters, except?: keyof TicketFilters): boolean {
    return (
        (except === 'hasThread' || !filters.hasThread || ticket.thread !== null) &&
        FILTER_FIELDS.every(({ key }) => except === key || filters[key].length === 0 || FIELDS[key].valuesOf(ticket, []).some((value) => filters[key].includes(value.key)))
    );
}

export const narrowTickets = (tickets: LinearTicket[], filters: TicketFilters): LinearTicket[] => tickets.filter((ticket) => fits(ticket, filters));

const byLabel = (first: Value, second: Value): number => Number(first.key === NONE) - Number(second.key === NONE) || first.label.localeCompare(second.label);

/** The values of one filter on these tickets, with how many tickets each would show given the other filters. */
export function filterOptions(tickets: LinearTicket[], filters: TicketFilters, field: TicketFilterKey, teams: LinearTeam[]): (Value & { count: number })[] {
    const options = new Map<string, Value & { count: number }>();

    for (const ticket of tickets) {
        const isShown = fits(ticket, filters, field);

        for (const value of FIELDS[field].valuesOf(ticket, teams)) {
            const option = options.get(value.key) ?? { ...value, count: 0 };
            option.count += isShown ? 1 : 0;
            options.set(value.key, option);
        }
    }

    // "No priority" has the number 0 and comes last.
    return [...options.values()].sort(field === 'priorities' ? (first, second) => (Number(first.key) || 5) - (Number(second.key) || 5) : byLabel);
}

export const threadCount = (tickets: LinearTicket[], filters: TicketFilters): number => tickets.filter((ticket) => ticket.thread !== null && fits(ticket, filters, 'hasThread')).length;

/** The names of the filters that are on, as the title shows them. */
export function filterNames(filters: TicketFilters, teams: LinearTeam[]): string[] {
    const nameOf = (field: TicketFilterKey, key: string): string => {
        switch (field) {
            case 'priorities':
                return PRIORITIES[Number(key)] ?? 'No priority';
            case 'teams':
                return teamName(teams, key);
            case 'pullRequests':
                return key === 'none' ? PULL_REQUEST_LABELS.none : `${PULL_REQUEST_LABELS[key] ?? key} PR`;
            default:
                return key !== NONE ? key : field === 'labels' ? 'No label' : 'No project';
        }
    };

    return [...FILTER_FIELDS.flatMap(({ key }) => filters[key].map((value) => nameOf(key, value))), ...(filters.hasThread ? ['Has a thread'] : [])];
}

export type TicketPart = { key: string; title: string; note: string | null; tickets: LinearTicket[] };
export type TicketGroup = TicketPart & {
    /** The state in Linear that all its tickets share, for the icon and the tint. Null for the tickets with a thread, and for other groups than those by status. */
    state: LinearTicket | null;
    hasThreads: boolean;
    /** Folded until the person opens it: its key is stored while it is open, not while it is folded. */
    startsFolded: boolean;
    /** The second level. Null without one, and when all tickets are in the same cycle: the panel names that one already. */
    parts: TicketPart[] | null;
};

const TYPE_ORDER = ['unstarted', 'triage', 'backlog', 'started', 'completed'];

/** Tickets to start first, then the ones that are under way in the order of the team's states, then the finished ones. */
const stateRank = (ticket: LinearTicket): number => (TYPE_ORDER.indexOf(ticket.stateType) + 1) * 1_000_000 + ticket.statePosition;

const hasOpenThread = (ticket: LinearTicket): boolean => ticket.thread !== null && !isDone(ticket);

/** “Mar 2 to Mar 8”, in the days of the reader. */
export function spanWords({ startsAt, endsAt }: { startsAt: string; endsAt: string }): string {
    const day = (iso: string) => new Date(iso).toLocaleDateString('en-US', { month: 'short', day: 'numeric' });

    return `${day(startsAt)} to ${day(endsAt)}`;
}

/** The places of a ticket at one level: more than one only for its labels. A lower rank comes first; the same rank goes by title. */
function placesOf(ticket: LinearTicket, grouping: TicketGrouping, teams: LinearTeam[], isMine: boolean): { key: string; title: string; note?: string; rank: number }[] {
    const from = (field: TicketFilterKey) => FIELDS[field].valuesOf(ticket, teams).map((value) => ({ key: value.key, title: value.label, rank: value.key === NONE ? 1 : 0 }));

    switch (grouping) {
        case 'status':
            // Your own threads wait for you, so they come first. What others work on comes after what is free.
            return hasOpenThread(ticket)
                ? [{ key: 'threads', title: isMine ? 'Your threads' : 'Somebody has a thread', rank: isMine ? 0 : 4_000_000 - 1 }]
                : [{ key: ticket.stateName, title: ticket.stateName, rank: stateRank(ticket) }];
        case 'cycle':
            return [ticket.cycleSpan === null ? { key: NONE, title: 'No cycle', rank: Infinity } : { key: `${ticket.cycleSpan.label} ${ticket.cycleSpan.startsAt}`, title: ticket.cycleSpan.label, note: spanWords(ticket.cycleSpan), rank: Date.parse(ticket.cycleSpan.startsAt) }];
        case 'project':
            return from('projects');
        case 'priority':
            return [{ ...from('priorities')[0], rank: ticket.priority || 5 }];
        case 'label':
            return from('labels');
        case 'team':
            return from('teams');
    }
}

function split(tickets: LinearTicket[], grouping: TicketGrouping, teams: LinearTeam[], isMine: boolean): TicketPart[] {
    const parts = new Map<string, TicketPart & { rank: number }>();

    for (const ticket of tickets) {
        for (const { key, title, note = null, rank } of placesOf(ticket, grouping, teams, isMine)) {
            const part = parts.get(key) ?? { key, title, note, rank, tickets: [] };
            part.tickets.push(ticket);
            // Teams can have a state of the same name at another place.
            part.rank = Math.min(part.rank, rank);
            parts.set(key, part);
        }
    }

    // Two cycles without an end, or two "No cycle" parts, would subtract to NaN.
    return [...parts.values()].sort((first, second) => (first.rank === second.rank ? first.title.localeCompare(second.title) : first.rank < second.rank ? -1 : 1));
}

const COMPARE: Record<TicketOrder, (first: LinearTicket, second: LinearTicket) => number> = {
    priority: (first, second) => (first.priority || 5) - (second.priority || 5),
    newest: (first, second) => second.createdAt.localeCompare(first.createdAt),
    updated: (first, second) => second.updatedAt.localeCompare(first.updatedAt),
    title: (first, second) => first.title.localeCompare(second.title),
};

/** The groups of the list in their order, for the tickets of one tab. */
export function ticketGroups(tickets: LinearTicket[], { group, subgroup, order }: Pick<TicketView, 'group' | 'subgroup' | 'order'>, teams: LinearTeam[], isMine: boolean): TicketGroup[] {
    const sorted = [...tickets].sort(COMPARE[order]);

    if (sorted.length === 0) {
        return [];
    }
    if (group === null) {
        return [{ key: 'all', title: 'All tickets', note: null, tickets: sorted, state: null, hasThreads: false, startsFolded: false, parts: null }];
    }

    return split(sorted, group, teams, isMine).map((part) => {
        const isState = group === 'status' && !hasOpenThread(part.tickets[0]);
        const parts = subgroup === null ? null : split(part.tickets, subgroup, teams, isMine);

        return {
            ...part,
            key: `${group}:${part.key}`,
            state: isState ? part.tickets[0] : null,
            hasThreads: group === 'status' && !isState,
            startsFolded: isState && !isReadyToStart(part.tickets[0]),
            parts: subgroup === 'cycle' && parts?.length === 1 ? null : parts,
        };
    });
}

export const isFolded = (group: TicketGroup, collapsed: string[]): boolean => collapsed.includes(group.key) !== group.startsFolded;

/** The tickets with each sub-issue right under its parent, when the parent is among them too. */
export function nested(tickets: LinearTicket[]): { ticket: LinearTicket; isChild: boolean }[] {
    const here = new Set(tickets.map((ticket) => ticket.identifier));
    const childrenOf = (identifier: string | null) => tickets.filter((ticket) => ticket.parentIdentifier === identifier);
    const branch = (ticket: LinearTicket, isChild: boolean): { ticket: LinearTicket; isChild: boolean }[] => [{ ticket, isChild }, ...childrenOf(ticket.identifier).flatMap((child) => branch(child, true))];

    return tickets.filter((ticket) => ticket.parentIdentifier === null || !here.has(ticket.parentIdentifier)).flatMap((ticket) => branch(ticket, false));
}

/** The tickets on screen from top to bottom, each one once. */
export function shownTickets(groups: TicketGroup[], collapsed: string[]): LinearTicket[] {
    return [...new Set(groups.filter((group) => !isFolded(group, collapsed)).flatMap((group) => (group.parts ?? [group]).flatMap((part) => nested(part.tickets).map(({ ticket }) => ticket))))];
}
