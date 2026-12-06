/** The part of a conversation entry the unread line needs; `ConversationEntry` fits it. */
export type ConversationEntryLike =
    | { type: 'event'; item: { sequence: number } }
    | { type: 'person'; pending: boolean; message: { uuid: string | null; sentAt: string; readAfterSequence: number | null } };

/**
 * The index of the first entry that is new to a person who left after `afterSequence` at `since`: an event past the
 * position, a read message anchored past it, or a message still waiting that was sent after they left. Null when
 * nothing is new.
 */
export function unreadPosition(entries: ReadonlyArray<ConversationEntryLike>, afterSequence: number, since: string, readSequences: Record<string, number> = {}): number | null {
    const left = new Date(since).getTime();
    const index = entries.findIndex((entry) => {
        if (entry.type === 'event') {
            return entry.item.sequence > afterSequence;
        }

        const { message } = entry;

        if (entry.pending) {
            return new Date(message.sentAt).getTime() > left;
        }

        const anchor = message.readAfterSequence ?? (message.uuid === null ? null : (readSequences[message.uuid] ?? null));

        return anchor !== null && anchor > afterSequence;
    });

    return index === -1 ? null : index;
}
