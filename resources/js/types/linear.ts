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
    hasMore: boolean;
    repositoryByTeam: Record<string, string>;
};

/** What `LinearTickets::read()` gives the start screen. */
export type LinearTicketsData = {
    connection: 'connected' | 'expired' | 'none';
    canConnect: boolean;
    movesTickets: boolean;
    isPersonPicked: boolean;
    email: string;
    fetched: Fetched<LinearTicketList>;
};

/** What `LinearTickets::readTicket()` gives for one ticket. */
export type LinearTicketText = {
    identifier: string;
    bodyHtml: string;
    labels: string[];
    /** Somebody else who has the ticket by now. */
    takenBy: string | null;
    comments: { author: string; html: string; createdAt: string }[];
};

export type LinearPerson = { name: string; email: string };

/** A ticket in the composer, with what starting a thread does to it. */
export type PickedTicket = { ticket: LinearTicket; repository: string | null; movesTickets: boolean };
