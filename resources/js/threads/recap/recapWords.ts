import type { PersonRef } from '../../types/people.ts';
import type { ThreadQueue, ThreadRecap } from '../../types/threads.ts';
import { pauseLine, requestsWaiting } from '../queue/queueLabels.ts';
import { formatWhen } from '../../lib/format.ts';

/** The unread line: the clock time only, the day goes in the card's subtitle. */
export function unreadLineText(since: string): string {
    return `New since you left at ${new Date(since).toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' })}`;
}

export function recapTitle(recap: ThreadRecap, myFirstName: string): { title: string; subtitle: string } {
    return recap.since === null ? { title: `Catch up, ${myFirstName}`, subtitle: 'Only you see this' } : { title: 'Since you left', subtitle: formatWhen(recap.since) };
}

export function recapSubject(person: PersonRef | null, myId: number | null): string {
    if (person === null) {
        return 'Claude';
    }

    return myId !== null && person.id === myId ? 'You' : person.firstName;
}

/** The card's last row, computed from the live queue so it is never stale. */
export function recapNowLine({ queue, waitingCount, isWorking, workingFor, myId }: { queue: ThreadQueue | null; waitingCount: number; isWorking: boolean; workingFor: PersonRef | null; myId: number | null }): string {
    const waiting = waitingCount > 0 ? requestsWaiting(waitingCount) : null;

    if (queue?.pause) {
        return `${pauseLine(queue.pause, true)}.${waiting === null ? '' : ` ${waiting}.`}`;
    }

    if (isWorking) {
        const who = workingFor === null ? '' : ` for ${myId !== null && workingFor.id === myId ? 'you' : workingFor.firstName}`;

        return `Working${who} now.${waiting === null ? '' : ` ${waiting}.`}`;
    }

    return waiting === null ? 'Nothing queued. Waiting for the next request.' : `${waiting}.`;
}
