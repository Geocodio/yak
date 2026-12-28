import type { Fetched } from './async';
import type { ViewerState } from './shell';

/** Mirrors the array shapes of App\Services\Linear\LinearTickets. */
export type LinearTeam = {
    key: string;
    name: string;
    hasCycles: boolean;
    active: { label: string; endsAt: string } | null;
    next: { label: string; startsAt: string } | null;
};

/** The thread that works on a ticket. `ownerName` is null when it is the viewer's own. */
export type LinearTicketThread = { id: string; state: ViewerState; stateLine: string | null; ownerName: string | null };

export type LinearLabel = { name: string; color: string };

/** A pull request that is attached to the ticket. `state` is null when Linear does not say it. */
export type LinearPullRequest = { number: number; title: string; url: string; state: 'open' | 'draft' | 'merged' | 'closed' | null };

/** A ticket that another ticket names. */
export type RelatedTicket = Pick<LinearTicket, 'identifier' | 'title' | 'url' | 'teamKey' | 'stateName' | 'stateType' | 'stateColor' | 'stateProgress'> & { isTeamPrivate: boolean };

export type LinearTicket = {
    id: string;
    identifier: string;
    title: string;
    url: string;
    /** 0 is no priority, 1 is urgent and 4 is low. */
    priority: number;
    estimate: number | null;
    teamKey: string;
    stateName: string;
    stateType: string;
    /** A hex colour of Linear. */
    stateColor: string;
    /** Where the state stands among the states of its team. */
    statePosition: number;
    /** How full the ring of the state is, from 0 to 1. */
    stateProgress: number;
    createdAt: string;
    updatedAt: string;
    parentIdentifier: string | null;
    labels: LinearLabel[];
    pullRequests: LinearPullRequest[];
    cycleSpan: { label: string; startsAt: string; endsAt: string } | null;
    projectName: string | null;
    /** Whether the ticket is in the running or in the next cycle of its team. */
    cycle: 'active' | 'next' | null;
    isMine: boolean;
    /** Its team in Linear is not open to everybody there. */
    isTeamPrivate: boolean;
    thread: LinearTicketThread | null;
};

export type LinearTicketList = {
    /** The name of the viewer in Linear, or null when Linear knows nobody with their address. */
    person: string | null;
    urlKey: string;
    teams: LinearTeam[];
    tickets: LinearTicket[];
    /** The parts that Linear has more of than Yak reads: the viewer's open and finished tickets, and the unassigned ones in and outside these two cycles. */
    cutOff: ('mine' | 'done' | 'free' | 'rest')[];
    repositoryByTeam: Record<string, string>;
};

/** What `LinearTickets::read()` gives the start screen. */
export type LinearTicketsData = {
    connection: 'connected' | 'expired' | 'none';
    canConnect: boolean;
    movesTickets: boolean;
    isPersonPicked: boolean;
    email: string;
    /** What the account keeps of `TicketView`, as `readTicketView()` reads it. */
    arrangement: Record<string, unknown>;
    fetched: Fetched<LinearTicketList>;
};

/** What `LinearTickets::readTicket()` gives for one ticket. */
export type LinearTicketText = {
    identifier: string;
    bodyHtml: string;
    assigneeName: string | null;
    parent: (RelatedTicket & { childCount: number; doneCount: number }) | null;
    children: RelatedTicket[];
    relations: { kind: 'blocking' | 'blockedBy' | 'related'; ticket: RelatedTicket }[];
    /** Somebody else who has the ticket by now. */
    takenBy: string | null;
    comments: { author: string; html: string; createdAt: string }[];
};

export type LinearPerson = { name: string; email: string };

/** A ticket in the composer, with what starting a thread does to it. */
export type PickedTicket = { ticket: LinearTicket; repository: string | null; movesTickets: boolean };
