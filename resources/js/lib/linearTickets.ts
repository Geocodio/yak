import type { LinearTeam, LinearTicket, LinearTicketList } from '@/types/linear';

export type TicketScope = 'cycle' | 'next' | 'open';

export const SCOPE_LABELS: Record<TicketScope, string> = { cycle: 'This cycle', next: 'Next cycle', open: 'All open' };

export const PRIORITIES: Record<number, string> = { 1: 'Urgent', 2: 'High', 3: 'Medium', 4: 'Low' };

const DAY_MS = 86_400_000;

export const priorityLabel = (ticket: LinearTicket): string | null => PRIORITIES[ticket.priority] ?? null;

export const isDone = (ticket: LinearTicket): boolean => ticket.stateType === 'completed';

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

/** Whether tickets are missing from what is on screen. A long backlog says nothing about the tickets of this cycle. */
export function isCutOff({ cutOff, teams }: Pick<LinearTicketList, 'cutOff' | 'teams'>, scope: TicketScope, isOwnTab: boolean): boolean {
    if (isOwnTab) {
        return cutOff.includes('mine') || (scope === 'cycle' && cutOff.includes('done'));
    }
    const showsRest = scope === 'open' || (scope === 'cycle' && teams.some((team) => team.active === null && team.next === null));

    return cutOff.includes('free') || (showsRest && cutOff.includes('rest'));
}

/** A ticket that nobody works on yet, as far as Linear and Yak know. Only these ask for a start. */
export const isReadyToStart = (ticket: LinearTicket): boolean => ticket.thread === null && !['started', 'completed'].includes(ticket.stateType);

/** Why a ticket is no longer one to start, for the line above its text; null when it still is one, or has a thread of the viewer. */
export function underWayLine(ticket: LinearTicket): string | null {
    if (ticket.thread !== null) {
        return ticket.thread.ownerName === null ? null : `${ticket.thread.ownerName} already has a thread for this ticket.`;
    }
    if (isReadyToStart(ticket)) {
        return null;
    }
    const pulls = ticket.pullRequests;
    const withPulls = pulls.length === 0 ? '' : pulls.length === 1 ? `, with pull request #${pulls[0].number}` : `, with ${pulls.length} pull requests`;

    return `Linear has this ticket in “${ticket.stateName}”${withPulls}.${pulls.length === 0 && !isDone(ticket) ? ' It knows no pull request for it yet.' : ''}`;
}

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

/** The names of the cycles behind a scope, for the choice of one; undefined where there are none. */
export function cycleNames(scope: TicketScope, teams: LinearTeam[]): string | undefined {
    const names = teams.flatMap((team) => (scope === 'cycle' ? team.active : scope === 'next' ? team.next : null)?.label ?? []);

    return [...new Set(names)].join(', ') || undefined;
}

/** What starting a thread does to the ticket in Linear. */
export function startEffect(ticket: LinearTicket, movesTickets: boolean): string {
    const moves = movesTickets && ticket.stateType !== 'started';

    if (!ticket.isMine) {
        return `Starting assigns ${ticket.identifier} to you${moves ? ' and moves it to in progress' : ''}.`;
    }

    return moves ? `Starting moves ${ticket.identifier} to in progress.` : `${ticket.identifier} links to the new thread.`;
}
