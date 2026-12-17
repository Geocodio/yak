import type { ThreadMessage } from '@/types/threads';
import type { ConversationItem } from './conversationItem';

export type ConversationEntry = { type: 'person'; message: ThreadMessage; pending: boolean } | { type: 'event'; item: ConversationItem };

/** Remembers every uuid that was ever read, so a reconnect replay can never turn a read message back into a pending one. */
export function createReadTracker(): (readUuids: string[]) => string[] {
    const known = new Set<string>();

    return (readUuids) => {
        readUuids.forEach((uuid) => known.add(uuid));

        return [...known];
    };
}

function sameTime(a: ThreadMessage, b: ThreadMessage): number {
    return a.sentAt.localeCompare(b.sentAt);
}

/**
 * Orders read messages by the sequence at which Claude took them in, but never ahead of a message sent earlier:
 * walking back from the newest, each message's place is the earliest of its own and every later-sent message's.
 */
function sendOrderPlaces(messages: ThreadMessage[], anchorOf: (message: ThreadMessage) => number | null): Map<ThreadMessage, number> {
    const place = new Map<ThreadMessage, number>();
    let earliest = Infinity;

    for (let index = messages.length - 1; index >= 0; index--) {
        earliest = Math.min(earliest, anchorOf(messages[index])!);
        place.set(messages[index], earliest);
    }

    return place;
}

/**
 * Interleaves the person's messages with the model's events.
 * - messages and items are de-duplicated (by uuid or id, and by item key);
 * - an unread message is greyed and sits at the end;
 * - a read message with `readAfterSequence` follows every event at or below that sequence and precedes every later one;
 * - a message read live follows the event at its `readSequences` entry, or the answer when none is known, at the end of the events;
 * - a message the server already marks read without a sequence is earlier history and keeps send order at the top;
 * - a cancelled message is never hidden: Claude may have acted on it before its turn ended, so it shows as settled history like a read one;
 * - the person's messages never pass each other: a message read later than one sent after it moves up beside that one.
 */
export function mergeConversation(messages: ThreadMessage[], readUuids: string[], items: ConversationItem[], readSequences: Record<string, number> = {}): ConversationEntry[] {
    const live = new Set(readUuids);
    const unique = new Map<string, ThreadMessage>();
    messages.forEach((message) => unique.set(message.uuid ?? message.id, message));

    const visible = [...unique.values()].sort(sameTime);
    const isSettled = (message: ThreadMessage) => message.state === 'read' || message.state === 'cancelled';
    const isRead = (message: ThreadMessage) => isSettled(message) || (message.uuid !== null && live.has(message.uuid));
    const anchorOf = (message: ThreadMessage): number | null => message.readAfterSequence ?? (message.uuid === null ? null : (readSequences[message.uuid] ?? null));

    const history = visible.filter((message) => isSettled(message) && anchorOf(message) === null);
    const readInSendOrder = visible.filter((message) => isRead(message) && anchorOf(message) !== null);
    const places = sendOrderPlaces(readInSendOrder, anchorOf);
    const anchored = [...readInSendOrder].sort((a, b) => places.get(a)! - places.get(b)!);
    const justRead = visible.filter((message) => isRead(message) && !isSettled(message) && anchorOf(message) === null);
    const pending = visible.filter((message) => !isRead(message));

    const events = new Map<string, ConversationItem>();
    items.forEach((item) => events.set(item.key, item));
    const ordered = [...events.values()].sort((a, b) => a.sequence - b.sequence);

    const person = (message: ThreadMessage, isPending: boolean): ConversationEntry => ({ type: 'person', message, pending: isPending });
    const entries: ConversationEntry[] = history.map((message) => person(message, false));
    let next = 0;

    ordered.forEach((item) => {
        while (next < anchored.length && places.get(anchored[next])! < item.sequence) {
            entries.push(person(anchored[next++], false));
        }
        entries.push({ type: 'event', item });
    });

    anchored.slice(next).forEach((message) => entries.push(person(message, false)));
    justRead.forEach((message) => entries.push(person(message, false)));
    pending.forEach((message) => entries.push(person(message, true)));

    return entries;
}
