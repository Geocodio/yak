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

/** Questions that are not the thread's card, so a change of the card says nothing about their drafts. */
const isOwnQuestion = (key: string): boolean => key.includes(':open_question:') || key.includes(':review-question:');

function forget(isGone: (key: string) => boolean): void {
    for (const key of drafts.keys()) {
        if (isGone(key)) {
            drafts.delete(key);
        }
    }
}

/** Forgets the drafts of a thread's cards other than the one now shown, so a card that comes back starts empty. */
export function clearCardDrafts(threadId: string, keepCardKind: string | null): void {
    forget((key) => key.startsWith(`${threadId}:`) && !key.startsWith(`${threadId}:${keepCardKind}:`) && !isOwnQuestion(key));
}

/** Forgets the drafts of open questions that were answered or put away, also those of sub-threads. */
export function clearClosedQuestionDrafts(openQuestionIds: string[]): void {
    forget((key) => key.includes(':open_question:') && !openQuestionIds.some((id) => key.includes(`:open_question:${id}:`)));
}

/** Forgets the picked answers of a review's questions that somebody sent or Yak withdrew; one draft holds the answers of all its steps. */
export function clearClosedReviewDrafts(questionsId: number | null, openStepIds: string[]): void {
    for (const [key, { value }] of drafts) {
        if (!key.includes(':review-question:')) {
            continue;
        }
        const open = key.endsWith(`:review-question:${questionsId}`) ? Object.entries(value as Record<string, unknown>).filter(([stepId]) => openStepIds.includes(stepId)) : [];

        if (open.length === 0) {
            drafts.delete(key);
        } else {
            drafts.set(key, { value: Object.fromEntries(open), isChanged: true });
        }
    }
}

/** Forgets every draft, for a reader who leaves the thread. */
export function clearAllCardDrafts(): void {
    drafts.clear();
}
