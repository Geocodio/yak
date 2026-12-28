import type { ThreadQueuedMessage } from '../../types/threads.ts';

/** How many waiting messages show before the rest fold, so the live work stays in view. */
export const VISIBLE_QUEUED = 5;

export type QueuedGroup = { key: number; messages: ThreadQueuedMessage[] };

const nameOf = (message: ThreadQueuedMessage): string => message.author?.name ?? message.authorName ?? 'Yak';

/** Waiting messages in queue order; neighbours from one person and one channel share a name. */
export function groupQueued(messages: ThreadQueuedMessage[]): QueuedGroup[] {
    const groups: QueuedGroup[] = [];

    messages.forEach((message) => {
        const last = groups.at(-1);
        const previous = last?.messages.at(-1);

        if (last !== undefined && previous !== undefined && nameOf(previous) === nameOf(message) && previous.author?.id === message.author?.id && previous.sourceLabel === message.sourceLabel && previous.mode === message.mode) {
            last.messages.push(message);
        } else {
            groups.push({ key: message.id, messages: [message] });
        }
    });

    return groups;
}

/** The most recently sent waiting message whose text the person may edit, which the up arrow edits. */
export function latestEditable(messages: ThreadQueuedMessage[]): ThreadQueuedMessage | undefined {
    return messages.filter((message) => message.canEditText).reduce<ThreadQueuedMessage | undefined>((newest, message) => (newest !== undefined && newest.id > message.id ? newest : message), undefined);
}
