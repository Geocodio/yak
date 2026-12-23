import { useCallback, useRef, useState, type SetStateAction } from 'react';

/** What each field holds, and whether that is something other than the field starts with. */
const drafts = new Map<string, { value: unknown; isChanged: boolean }>();

/**
 * State of a card that survives the card being mounted somewhere else, as when a rotation moves it between the
 * conversation and the area above the composer. Without a key it is plain state.
 */
export function useCardDraft<T>(key: string | undefined, initial: T): [T, (next: SetStateAction<T>) => void] {
    const [value, setValue] = useState<T>(() => (key !== undefined && drafts.has(key) ? (drafts.get(key)?.value as T) : initial));
    const initialRef = useRef(initial);
    initialRef.current = initial;
    const set = useCallback(
        (next: SetStateAction<T>) =>
            setValue((previous) => {
                const resolved = typeof next === 'function' ? (next as (previous: T) => T)(previous) : next;

                if (key !== undefined) {
                    drafts.set(key, { value: resolved, isChanged: JSON.stringify(resolved) !== JSON.stringify(initialRef.current) });
                }

                return resolved;
            }),
        [key],
    );

    return [value, set];
}

/** True while a card holds something the person picked or typed and did not send; it lives only in this page. */
export function holdsCardDrafts(): boolean {
    // The failure of an action is on the card too, but nobody typed it.
    return [...drafts].some(([key, { isChanged }]) => isChanged && !key.endsWith(':error'));
}

/** The key of one field of one card of one thread. */
export function cardDraftKey(threadId: string, cardKind: string, field: string): string {
    return `${threadId}:${cardKind}:${field}`;
}

/**
 * Forgets the drafts of a thread's cards other than the one now shown, so a card that comes back starts empty. Open
 * questions have cards of their own, also for sub-threads: their drafts go once the question is answered or put away.
 */
export function clearCardDrafts(threadId: string, keepCardKind: string | null, openQuestionIds: string[]): void {
    for (const key of drafts.keys()) {
        const isKept = key.includes(':open_question:')
            ? openQuestionIds.some((id) => key.includes(`:open_question:${id}:`))
            : !key.startsWith(`${threadId}:`) || key.startsWith(`${threadId}:${keepCardKind}:`);

        if (!isKept) {
            drafts.delete(key);
        }
    }
}
