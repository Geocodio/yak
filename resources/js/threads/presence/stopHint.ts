import type { PersonRef } from '../../types/people.ts';
import { namesSentence } from './people.ts';

/**
 * The lines of the hover hint on Stop: whose work a stop would end, then who is here.
 * Null while the multiplayer layer is off, so a thread with one person shows no hint.
 */
export function stopHint({ requester, others, myId, isLayerOn }: { requester: PersonRef | null; others: PersonRef[]; myId: number | null; isLayerOn: boolean }): string[] | null {
    if (!isLayerOn) {
        return null;
    }

    const first = requester === null ? "Stops Claude's current work" : `Stops Claude's work for ${requester.id === myId ? 'you' : requester.firstName}`;

    return others.length === 0 ? [first] : [first, `${namesSentence(others)} ${others.length === 1 ? 'is' : 'are'} here`];
}
