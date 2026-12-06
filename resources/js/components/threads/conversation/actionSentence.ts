import type { ThreadEventDataMap } from '@/types/thread-events';

type Action = ThreadEventDataMap['action'];

/** What the actor did, after their name; the request's owner is named when known. */
export function actionSentence(action: Action): string {
    const owner = action.forPerson === null ? null : `${action.forPerson.firstName}'s`;

    switch (action.kind) {
        case 'turn.stopped':
            return 'stopped Claude';
        case 'queue.removed':
            return `removed ${owner ?? 'a'} waiting request`;
        case 'queue.steered':
            return `added ${owner ?? 'a'} waiting request to the current work`;
        case 'queue.queued':
            return `moved ${owner ?? 'a'} request back to the queue`;
        case 'queue.resumed':
            return 'resumed the queue';
        case 'queue.reordered':
            return `moved ${owner ?? 'a'} request up the queue`;
        case 'queue.started':
            return 'started the next request';
    }
}
