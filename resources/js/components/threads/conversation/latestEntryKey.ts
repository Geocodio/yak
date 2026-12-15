import type { ConversationEntry } from './mergeConversation';

/**
 * The key of the newest thing in the conversation: a person's message when one ends it, otherwise the event with the
 * highest sequence. A running turn's live line sits last but carries the sequence of its first step, so a note that
 * arrives above it is still the newest.
 */
export function latestEntryKey(entries: ReadonlyArray<ConversationEntry>): string {
    const last = entries.at(-1);

    if (last === undefined) {
        return '';
    }

    if (last.type === 'person') {
        return String(last.message.uuid ?? last.message.id);
    }

    return entries.reduce((newest, entry) => (entry.type === 'event' && entry.item.sequence > newest.sequence ? entry.item : newest), last.item).key;
}
