import type { LinearTeam, LinearTicket, LinearTicketList } from '@/types/linear';

export type TicketScope = 'cycle' | 'next' | 'open';

export const SCOPE_LABELS: Record<TicketScope, string> = { cycle: 'This cycle', next: 'Next cycle', open: 'All open' };

const PRIORITIES: Record<number, string> = { 1: 'Urgent', 2: 'High', 3: 'Medium', 4: 'Low' };

/** The states of a thread that wait for the viewer. */
const WAITS_FOR_VIEWER = ['needs_you', 'review_for_you', 'ready_to_merge', 'your_turn'];

const DAY_MS = 86_400_000;

export const priorityLabel = (ticket: LinearTicket): string | null => PRIORITIES[ticket.priority] ?? null;

export const isDone = (ticket: LinearTicket): boolean => ticket.stateType === 'completed';

const byPriority = (first: LinearTicket, second: LinearTicket): number => (first.priority || 5) - (second.priority || 5);

/** The teams the list is about: the picked one, or all of them. */
export const teamsOf = (list: LinearTicketList, teamKey: string | null): LinearTeam[] => list.teams.filter((team) => teamKey === null || team.key === teamKey);

/** What a scope comes down to: teams without a cycle show everything that is open, and a cycle that no team has gives way to the one they have. */
export function scopeOf(scope: TicketScope, teams: LinearTeam[]): TicketScope {
    const hasActive = teams.some((team) => team.active !== null);
    const hasNext = teams.some((team) => team.next !== null);

    if (scope === 'open' || (!hasActive && !hasNext)) {
        return 'open';
    }

    return hasActive && (scope === 'cycle' || !hasNext) ? 'cycle' : 'next';
}

/** The scopes a person can pick: a cycle that does not exist is no choice. */
export function scopeChoices(teams: LinearTeam[]): TicketScope[] {
    const cycles: TicketScope[] = [...(teams.some((team) => team.active !== null) ? (['cycle'] as const) : []), ...(teams.some((team) => team.next !== null) ? (['next'] as const) : [])];

    return cycles.length === 0 ? [] : [...cycles, 'open'];
}

/** The tickets of a scope. A team without cycles has no other place for its open tickets, so they stand beside this cycle of the other teams. */
export function ticketsIn(list: LinearTicketList, scope: TicketScope, teamKey: string | null): LinearTicket[] {
    const withoutCycles = list.teams.filter((team) => team.active === null && team.next === null).map((team) => team.key);
    const isInScope = (ticket: LinearTicket): boolean => {
        if (scope === 'open' || (scope === 'cycle' && withoutCycles.includes(ticket.teamKey))) {
            return !isDone(ticket);
        }

        return ticket.cycle === (scope === 'cycle' ? 'active' : 'next');
    };

    return list.tickets.filter((ticket) => (teamKey === null || ticket.teamKey === teamKey) && isInScope(ticket));
}

export type TicketGroup = { key: 'waiting' | 'going' | 'todo' | 'loose' | 'held'; label: string | null; tickets: LinearTicket[] };

/** The viewer's open tickets, the ones that wait for them first, and the finished ones apart. */
export function ownGroups(tickets: LinearTicket[]): { groups: TicketGroup[]; done: LinearTicket[] } {
    const mine = tickets.filter((ticket) => ticket.isMine);
    const open = mine.filter((ticket) => !isDone(ticket));
    const waiting = open.filter((ticket) => ticket.thread !== null && WAITS_FOR_VIEWER.includes(ticket.thread.state));
    const going = open.filter((ticket) => !waiting.includes(ticket) && (ticket.thread !== null || ticket.stateType === 'started'));
    const todo = open.filter((ticket) => !waiting.includes(ticket) && !going.includes(ticket)).sort(byPriority);
    const groups: TicketGroup[] = [
        { key: 'waiting', label: 'Waiting for you', tickets: waiting },
        { key: 'going', label: 'In progress', tickets: going },
        { key: 'todo', label: 'Not started', tickets: todo },
    ];

    return { groups: groups.filter((group) => group.tickets.length > 0), done: mine.filter(isDone) };
}

/** The tickets without an owner, the ones somebody already has a thread for last. */
export function freeGroups(tickets: LinearTicket[]): TicketGroup[] {
    const free = tickets.filter((ticket) => !ticket.isMine).sort(byPriority);
    const groups: TicketGroup[] = [
        { key: 'loose', label: null, tickets: free.filter((ticket) => ticket.thread === null) },
        { key: 'held', label: 'Somebody has a thread', tickets: free.filter((ticket) => ticket.thread !== null) },
    ];

    return groups.filter((group) => group.tickets.length > 0);
}

export const countOf = (groups: TicketGroup[]): number => groups.reduce((sum, group) => sum + group.tickets.length, 0);

function dayWords(iso: string, now: number): string {
    const at = new Date(iso);

    return Math.abs(at.getTime() - now) < 6 * DAY_MS ? at.toLocaleDateString('en-US', { weekday: 'long' }) : at.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
}

/** The name and the date of the cycle on screen. Teams whose cycles differ have neither in common. */
export function cycleLine(scope: TicketScope, teams: LinearTeam[], now: number = Date.now()): { label: string; date: string | null } {
    if (scope === 'open') {
        return { label: 'All open tickets', date: teams.some((team) => team.hasCycles) ? null : 'No cycles in your teams' };
    }

    const lines = teams.flatMap((team) => {
        if (scope === 'cycle') {
            return team.active === null ? [] : [{ label: team.active.label, date: `ends ${dayWords(team.active.endsAt, now)}` }];
        }

        return team.next === null ? [] : [{ label: team.next.label, date: `starts ${dayWords(team.next.startsAt, now)}` }];
    });
    const labels = new Set(lines.map((line) => line.label));
    const dates = new Set(lines.map((line) => line.date));

    return { label: labels.size === 1 ? lines[0].label : SCOPE_LABELS[scope], date: dates.size === 1 ? lines[0].date : null };
}

/** What starting a thread does to the ticket in Linear. */
export function startEffect(ticket: LinearTicket, movesTickets: boolean): string {
    const moves = movesTickets && ticket.stateType !== 'started';

    if (!ticket.isMine) {
        return `Starting assigns ${ticket.identifier} to you${moves ? ' and moves it to in progress' : ''}.`;
    }

    return moves ? `Starting moves ${ticket.identifier} to in progress.` : `${ticket.identifier} links to the new thread.`;
}
