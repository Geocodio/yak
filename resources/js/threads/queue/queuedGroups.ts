import type { ThreadQueuedMessage } from '../../types/threads.ts';

/** How many waiting messages show before the ones after them fold, so the live work stays in view. */
export const VISIBLE_QUEUED = 5;

export type QueuedGroup = { key: number; messages: ThreadQueuedMessage[] };

/** Text that Yak writes and that runs in the name of a person: it carries that person, who did not write it. */
export const isWrittenByYak = (message: ThreadQueuedMessage): boolean => message.source === 'stack' || message.source === 'automation';

/** Who wrote a waiting message, and their face when the thread is shared. */
export function speakerOf(message: ThreadQueuedMessage): { name: string; person: ThreadQueuedMessage['author'] } {
    return isWrittenByYak(message) ? { name: 'Yak', person: null } : { name: message.author?.name ?? message.authorName ?? 'Yak', person: message.author };
}

const isSameSpeaker = (one: ThreadQueuedMessage, other: ThreadQueuedMessage): boolean => speakerOf(one).name === speakerOf(other).name && speakerOf(one).person?.id === speakerOf(other).person?.id;

/** Waiting messages in queue order; neighbours from one person and one channel share a name. */
export function groupQueued(messages: ThreadQueuedMessage[]): QueuedGroup[] {
    const groups: QueuedGroup[] = [];

    messages.forEach((message) => {
        const last = groups.at(-1);
        const previous = last?.messages.at(-1);

        if (last !== undefined && previous !== undefined && isSameSpeaker(previous, message) && previous.sourceLabel === message.sourceLabel && previous.mode === message.mode) {
            last.messages.push(message);
        } else {
            groups.push({ key: message.id, messages: [message] });
        }
    });

    return groups;
}

/**
 * The waiting messages in view, and the ones that fold between them. The newest `newestCount` always show, so a message
 * that someone just sent never disappears. A message with something open or to say, `openIds`, opens the fold.
 */
export function foldQueued(messages: ThreadQueuedMessage[], newestCount: number, openIds: (number | null)[]): { first: ThreadQueuedMessage[]; folded: ThreadQueuedMessage[]; newest: ThreadQueuedMessage[] } {
    const newestStart = Math.max(VISIBLE_QUEUED, messages.length - newestCount);
    const folded = messages.slice(VISIBLE_QUEUED, newestStart);

    return folded.length === 0 || folded.some((message) => openIds.includes(message.id))
        ? { first: messages, folded: [], newest: [] }
        : { first: messages.slice(0, VISIBLE_QUEUED), folded, newest: messages.slice(newestStart) };
}

/** The most recently sent waiting message whose text the person may edit, which the up arrow edits. */
export function latestEditable(messages: ThreadQueuedMessage[]): ThreadQueuedMessage | undefined {
    return messages.filter((message) => message.canEditText).reduce<ThreadQueuedMessage | undefined>((newest, message) => (newest !== undefined && newest.id > message.id ? newest : message), undefined);
}
